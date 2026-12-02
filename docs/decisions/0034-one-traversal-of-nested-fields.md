# 0034: One traversal of nested fields, on the server and on the client

- Status: proposed (a plan to validate: no code yet)
- Date: 2026-12-02
- Issue: [#341](https://github.com/folkloreinc/laravel-panneau/issues/341), [folkloreinc/panneau-js#557](https://github.com/folkloreinc/panneau-js/issues/557), [folkloreinc/laravel-folklore#218](https://github.com/folkloreinc/laravel-folklore/issues/218)

## Context

A value that holds fields is walked in three steps: a localized field has one value per locale; a group or a compound field has `fields`; a repeater has blocks, each with the fields of its type. Each purpose writes that walk again, on both sides, and the copies differ. Read on `v5.x` at `42c44b3a` (laravel-panneau), `4110d07` (panneau-js) and `2220382` (laravel-folklore `v2.x`).

Since #341 was written, part of it was fixed walk by walk: `ItemSerializer::references()` is gone (#349), `ValidatesEachLocale` is gone and `Field::collectRules()` calls `collectNestedRules()` for each locale (#352), `MediaReferences::preload()` is gone (#366), the search preloads like a list (#350), and `describe` goes into repeaters and keys examples by locale (#353). Each of those fixes added to one walk what another already had. The walks are still separate:

| # | Purpose | Where | How it walks |
|---|---|---|---|
| 1 | Serialize | `Field::serialize()`, `Group::serializeValue()`, `Repeater::serializeValue()` | Each container recurses itself; locales in `Field::serialize()` |
| 2 | Rules | `Form::rules()`, `Field::collectRules()`, `Group`/`Repeater::collectNestedRules()` | Each container calls `Form::rules()` again; locales in `Field::collectRules()` |
| 3 | Extract | `Form::extract()`, `Field::extract()`, `Group`/`Repeater::extractValue()` | Same shape, written again |
| 4 | Prepare | `Form::prepare()`, `Field::prepare()`, `Group`/`Repeater::prepareValue()` and `prepareAbsent()` | Same shape, written again, plus a walk without values for `prepareAbsent()` |
| 5 | References | `ItemSerializer::mapNested()`, `mapContainer()`, `mapFields()` | `instanceof Group\|Repeater`, then `instanceof Relation\|Media\|Link`; run twice (queue, convert) |
| 6 | Preload | `ItemSerializer::preload()` | Walk 5 with the queue, after resolving every field once more |
| 7 | Examples | `Agents\Tools\Describe::examples()` | `instanceof Group`, `instanceof Repeater`, over the definition and the fields side by side |
| 8 | Definition | `DefinitionBuilder::resolveFieldReferences()`, `Agents\ResourceDescription::fields()` | Over the definition arrays: `fields`, `types`, `typeSet` |
| 9 | Path to a stored value | `Field::storesReference()`, `SaveContext::previous()`, `File::currentValue()` | `data_get()` with `*` for indices |

What the copies still disagree on:

- **Whether a value is keyed by locale** is decided in nine places, with five different tests: `is_array` (`Field::serialize()`, `extract()`, `prepare()`), not a list (`ItemSerializer::mapNested()`), not a list and no `id` key (`isLocalizedRelation()`, `MediaReferences::references()`, `Relation::queueIds()`), no `id` key but a list allowed (`MediaReferences::entries()`), no `type` key (`isLocalizedLink()`). Two consequences read from the code, not run: a localized `Relation` or `Media` in an admin whose locales include `id` (Indonesian) is never seen as localized when it has a value in that locale; and a localized multiple `Media` stored as a plain list is serialized entry by entry by `Field::serialize()`, as if each entry were a locale, while `MediaReferences` would have read it as one value.
- **Which fields hold references** is a closed list in `ItemSerializer`: a field type of a plugin never gets its references converted, and a container that extends neither `Group` nor `Repeater` is never entered.
- **`Link` holds a field** (`fileField()`, a `Media`) that only `ItemSerializer::link()` and `Link::collectNestedRules()` know about.
- **A list is resolved twice.** `preload()` calls `resolve()` on every field of every item to queue its references, then `serialize()` resolves them again: `resolveUsing()` closures run twice per item.
- **A consumer rewrites the walk.** laravel-folklore's `Blocks` overrides `serialize()`, `collectNestedRules()`, `extractValue()`, `prepareValue()` and `prepareAbsent()`, each to build its block types first and to put the `id` of blocks back, and reads the protected `Repeater::$types`.

The client has the same walks, listed under [The client](#the-client).

## Decision

One traversal of the field tree on each side, with the same steps and the same paths, and every purpose a visitor of it. A field says what it holds; it no longer walks.

### The path grammar

Both sides produce and read the same dot paths, which are those of validation errors today:

```
path    = field *( "." step )
step    = locale        ; after a localized field:  title.fr
        | index         ; after a list of blocks:   blocks.2
        | field         ; after a level:            blocks.2.caption, address.city
        | part          ; inside a value a field owns: link.label.fr, tags.0
```

The order is fixed: field, then its locale when it is localized, then the index when it is a list, then the child field. `blocks.fr.2.image` is the image of the third block of the French list. A path without a value writes `*` for a locale or an index (`blocks.*.*.image`), as `prepareAbsent()` does today.

A *part* is a key of a value that isn't a field: the `city` of an address, the `label` of a link, the entries of `tags`. Parts belong to the leaf that owns them (its hooks on the server, `getFieldParts()` on the client), and the traversal stops at the leaf.

### Locales, expanded once

The traversal alone decides that a value is keyed by locale, with one rule:

- **Writing** (rules, extract, prepare): the value of a localized field is an object keyed by the configured locales. The traversal adds the rule of the object (`required` when a locale is required, `array`, the server rules of `rules()`), then visits the value of each configured locale.
- **Reading** (serialize, references): a `stdClass` or an `ArrayObject` is read as an array. The value is keyed by locale when it is an empty array, or an array that isn't a list and has at least one configured locale among its keys; every key is then visited. Anything else (a scalar, a list, an object with none of the locales) is visited once, without a locale: a value stored before the field was localized stays readable, as `Relation`, `Media` and `Link` allow today.

The `id` and `type` key tests go away. So do the localized branches of `Field::serialize()`, `collectRules()`, `extract()` and `prepare()`.

### The contract of a field that holds fields

```php
namespace Panneau\Contracts\Fields;

interface NestsFields
{
    /**
     * Every set of fields the field can hold, whatever its value: the `fields` of a group, the
     * `fields` of each block of a repeater, the fields of each of its `types`.
     *
     * @return list<FieldSet>
     */
    public function fieldSets(): array;

    /**
     * The levels of one value (one locale of a localized field): the value of a group is one
     * level, each block of a list is one, with the fields of its type.
     *
     * @return iterable<FieldLevel>
     */
    public function levels(mixed $value): iterable;
}
```

```php
namespace Panneau\Fields\Traversal;

final readonly class FieldSet
{
    /**
     * @param  list<Field>  $fields
     * @param  bool  $list  The value is a list of levels: paths have an index before the fields.
     * @param  string|null  $type  The id of the block type, in a list with types.
     */
    public function __construct(public array $fields, public bool $list = false, public ?string $type = null) {}
}

final readonly class FieldLevel
{
    /**
     * @param  list<Field>  $fields  The fields of the level.
     * @param  array<array-key, mixed>|object  $values  Their values, read with data_get().
     * @param  int|null  $index  The index of the level in a list. Null: the value is the level.
     * @param  array<string, mixed>  $keeps  Keys that aren't fields and stay in the level: the
     *                                       `type` of a block, an `id`.
     */
    public function __construct(public array $fields, public array|object $values, public ?int $index = null, public array $keeps = []) {}
}
```

- `Group` returns one set and one level. `Repeater` returns one set per type (or one, with `fields()`), all with `list: true`, and one level per block, with `keeps: ['type' => …]` when it has types. `Credits` and `Sessions` inherit it.
- A trait, `Panneau\Fields\Concerns\WalksFieldSets`, gives `levels()` from `fieldSets()` for values that are arrays: a container of a plugin implements `fieldSets()` only.
- **The sets are what the definition says.** The protocol has three shapes for a field that holds fields: `fields`; `fields` with `multiple`; `types` (or `typeSet`). The client only has the definition, so `fieldSets()` and `typeDefinition()` must agree, and `levels()` may only differ from the trait in how it *reads* a value (a collection of entities rather than arrays), never in which fields it finds. A shared fixture checks the built-in fields (see [Tests](#tests)).
- **A value is rebuilt from its levels**, wherever a visitor returns values (serialize, extract, prepare, references): the fields of the level, then its `keeps`; a list from its levels in order. An undeclared key is dropped, as today.
- `Repeater::fieldsOfBlock()` (added by #117, not released) is removed: `levels()` replaces it.

`Link` and `Address` don't implement it: their keys are parts, not fields. `Link` keeps its file through the contract below.

### The contract of a field that holds references

```php
namespace Panneau\Contracts\Fields;

interface ReferencesItems
{
    /**
     * Queues the items that one value references, so that those of a page of items are found
     * at once.
     */
    public function queueReferences(mixed $value, References $references): void;

    /**
     * One value, with references in place of ids and items.
     */
    public function withReferences(mixed $value, References $references): mixed;
}
```

`Relation`, `Media` (and `Image`) and `Link` implement it; `Link` passes its `file` to `fileField()`. Both methods get one value: one locale, never the object of locales. `References` is what a field needs from the request: `queue(Resource|string $resource, string $id)`, `item(Resource|string $resource, string $id): ?object`, `reference(Resource|string|null $resource, object $item): ?array` (today's `ItemSerializer::reference()`), and the media methods of `MediaReferences`, per value. It is `MediaReferences` under an interface (see open question 2).

The `instanceof Relation|Media|Link` tests of `ItemSerializer`, `nestedReferences()`, `mapRelation()`, `relationEntries()`, `link()`, `queueLink()`, `linkValue()`, `page()` and `pageResource()` move into those three fields, about 330 lines.

### The traversal

```php
namespace Panneau\Fields\Traversal;

/** @internal */
final class Traversal
{
    /** @param  list<string>  $locales  The locales of the panel. */
    public function __construct(array $locales);

    /**
     * Visits each value of each field, depth first: a localized field once per locale, then
     * the levels of a field that nests fields.
     *
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>|object  $values
     */
    public function walk(array $fields, array|object $values, Visitor $visitor, string $prefix = ''): void;

    /**
     * The same walk, returning the values rebuilt from what the visitor returns.
     *
     * @return array<string, mixed>
     */
    public function map(array $fields, array|object $values, Visitor $visitor, string $prefix = ''): array;

    /**
     * Visits every field of the tree without values, through `fieldSets()`, with `*` paths.
     *
     * @param  Closure(Field, string $path, list<PathStep> $steps): void  $visit
     */
    public function fields(array $fields, Closure $visit, string $prefix = ''): void;

    /**
     * The steps from the fields to a path: null when the path names no field. With values, a
     * block gives the fields of its type; without, a field found in any type.
     *
     * @return list<PathStep>|null
     */
    public function steps(array $fields, string $path, array|object|null $values = null): ?array;
}

/** @internal */
abstract class Visitor
{
    /** The fields of a level to visit. Default: all. Rules and extract: those that apply. */
    public function fieldsOf(FieldLevel $level, FieldNode|null $parent): array;

    /** A field of a level that has no value there (`prepareAbsent()`). */
    public function absent(Field $field, string $path): void {}

    /** A localized field, before its locales: the rule of the object of locales. */
    public function localized(FieldNode $node): void {}

    /** One value, before its levels. False: don't go in. */
    public function enter(FieldNode $node): bool { return true; }

    /** One value, after its levels: `$node->value` is rebuilt from them. Returns the value. */
    public function leave(FieldNode $node): mixed { return $node->value; }
}

final readonly class FieldNode
{
    public Field $field;
    public mixed $value;       // one value: one locale of a localized field
    public string $path;       // blocks.fr.2.image
    public ?string $locale;    // the locale of this value, or of the nearest localized field above
    public ?FieldLevel $level; // the level the field is in: its siblings, for visibleWhen
    public int $depth;         // 0 at the top
}

final readonly class PathStep
{
    public string $kind;       // field | locale | index | part
    public string|int $key;    // the name, the locale, the index or `*`, the part
    public ?Field $field;      // for a field step
    public ?string $type;      // for an index step in a list with types
}
```

The traversal is bound in the container, scoped, with the locales of the current panel. `Traversal`, `Visitor` and the visitors are `@internal` in 5.0 (open question 4); the two contracts, `FieldSet`, `FieldLevel` and the per-value hooks of `Field` are the public API.

### What a field overrides

The hooks for one value stay, with their signatures. A leaf field type (most of them, in the package and in plugins) changes nothing.

| Method | Today | After | A site or a plugin writes |
|---|---|---|---|
| `resolve(object $item): mixed` | Reads, then `serialize()` | Unchanged, still overridable (`Password`, laravel-folklore's `PageSlug` and `Blocks` read their value another way) | Nothing |
| `resolveUsing(Closure)` | | Unchanged | Nothing |
| `serialize(mixed $value): mixed` | Public, overridable, splits locales | `final`: runs the traversal on this field | `serializeValue()` |
| `serializeValue(mixed $value): mixed` | One locale; `Group` and `Repeater` recurse in it | One value. On a field that nests fields, it gets the value rebuilt from its levels, already serialized. `Group` and `Repeater` no longer define it | A leaf: nothing. A subclass of `Group` or `Repeater` that recursed in it: delete the recursion |
| `collectRules(RuleSet, string $path, mixed $value, array $siblings, string $prefix, ValidationContext)` | Public, overridable, splits locales | `final`: adds the rules of one value. The object of locales is the traversal's | `collectNestedRules()`, with `$context->locale` (`Slug` and `Relation` move there) |
| `valueRules(ValidationContext): array` | | Unchanged | Nothing |
| `collectNestedRules(RuleSet, string $path, mixed $value, ValidationContext): void` | Parts of a value; `Group` and `Repeater` call `Form::rules()` in it | Parts of one value only (`{path}.*`, `{path}.city`). The rules of nested fields are the traversal's. `Repeater` keeps `{path}.*` and `{path}.*.type` | A leaf: nothing. A container: delete the call to `Form::rules()` |
| `extract(mixed, ValidationContext): mixed` | Public, overridable | `final` | `extractValue()` |
| `extractValue(mixed, ValidationContext): mixed` | One locale; containers recurse | One value; on a container, rebuilt from its levels (declared fields and `keeps`) | A leaf: nothing. A container that put a key back (an `id`): `keeps` in `levels()` |
| `prepare(mixed, string $path, SaveContext): mixed` | Public, overridable | `final` | `prepareValue()` |
| `prepareValue(mixed, string $path, SaveContext): mixed` | One locale; containers recurse | One value; on a container, after its levels are prepared | A leaf: nothing. A container: delete the recursion, keep what it does to its own value |
| `prepareAbsent(string $path, SaveContext): void` | Containers pass it to their fields | Called by the traversal on every field under an absent or replaced value, with `*` paths, through `fieldSets()`. `Group` and `Repeater` no longer define it | A leaf (`File`): nothing. A container: delete it |
| `omits()`, `isStored()`, `example()`, `toDefinition()`, `typeDefinition()` | | Unchanged | Nothing |
| `Repeater::fieldsOfBlock(array $block)` | Unreleased | Removed | `levels()` |
| `Group::getFields()`, `Repeater::getFields()` | | Unchanged | Nothing |
| `ValidationContext` | | Gains `?string $locale`: the locale of the value being validated, kept by `nested()` | |
| `Form::rules()`, `extract()`, `prepare()`, `validate()` | Loops over a level | Same signatures; each runs its visitor | Nothing |
| `ItemSerializer::serialize()`, `preload()` | | Same signatures | Nothing |
| `ItemSerializer::reference(?Resource, object)` | Public | Kept, calls `References::reference()` | Nothing |
| `ItemSerializer::references()` | | Already removed (#349) | |
| `MediaReferences::queueMedia(Media, mixed)`, `references(Media, mixed)` | Take the value of the field, locales included | Take one value | Call them per locale, or use the field's `queueReferences()` |
| `PreloadsFields::preloadFields()` | | Unchanged: the fields at the top | Nothing |

A class that overrides a method made `final` fails when PHP loads it, which is the point: an override that would silently stop being called for nested values is worse.

### What each walk becomes

| # | Walk | Becomes |
|---|---|---|
| 1 | Serialize | Visitor `SerializeValues`: `leave()` calls `serializeValue()`. `Group::serializeValue()` and `Repeater::serializeValue()` removed |
| 2 | Rules | Visitor `CollectRules`: `fieldsOf()` is today's `Form::applicable()` (editable, visible with the level's values, sent in a partial update); `localized()` adds the rule of the object; `enter()` adds the value's rules and calls `collectNestedRules()` |
| 3 | Extract | Visitor `ExtractValues`, same `fieldsOf()`, `omits()` checked per field, `leave()` calls `extractValue()` |
| 4 | Prepare | Visitor `PrepareValues`: `leave()` calls `prepareValue()`, `absent()` calls `prepareAbsent()` on the field and, through `Traversal::fields()`, on what it holds; `isStored()` as today |
| 5 | References | Visitors `QueueReferences` and `ConvertReferences`, which call the two methods of `ReferencesItems`. `mapNested()`, `mapContainer()`, `mapFields()`, `queueNested()`, `convertNested()` removed; the top level and nested levels take the same path, `Media` and `Link` at the top included |
| 6 | Preload | `QueueReferences` over the fields at the top. The second `resolve()` of each item stays for now (open question 6) |
| 7 | Examples | `Describe::examples()` reads `fieldSets()` instead of `instanceof`: a container of a plugin gets its examples. Still pairs fields with the definition by name |
| 8 | Definition arrays | Left alone. They walk the protocol's definition (`fields`, `types`, `typeSet`), not fields with values; the keys are the contract, and the client's `walkFields()` is their equivalent |
| 9 | Path to a stored value | Left alone in 5.0: they read the stored item with `data_get()` and `*`, which the path grammar already matches. `Traversal::steps()` is there if one needs the field at a path |

Not walks, left alone: `DefinitionBuilder::defaultColumns()` (a test of the type of top-level fields), `FieldChecks::formValues()` and `FieldCheckController` (top-level fields only, by design), `EloquentRepository::preloadFields()`.

### The client

The same walk in `@panneau/protocol/runtime`, over definitions instead of field objects:

```ts
export interface TraversalOptions {
    locales: readonly string[];
    blockTypeSets?: Record<string, readonly BlockTypeDefinition[]>;
}

export interface FieldSet {
    fields: readonly FieldDefinition[];
    list: boolean;
    type?: string;
}

export interface FieldLevel {
    fields: readonly FieldDefinition[];
    values: Record<string, unknown>;
    index: number | null;
    type?: string;
}

export interface FieldNode {
    field: FieldDefinition;
    value: unknown;
    path: string;
    locale: string | null;
    level: FieldLevel | null;
    depth: number;
}

export type PathStep =
    | { kind: 'field'; name: string; field: FieldDefinition }
    | { kind: 'locale'; locale: string }
    | { kind: 'index'; index: number | '*'; type?: string }
    | { kind: 'part'; key: string };

/** `NestsFields::fieldSets()`: from `fields`, `multiple`, `types` and `typeSet`. */
export function getFieldSets(field: FieldDefinition, options: TraversalOptions): FieldSet[];

/** `NestsFields::levels()`: the block type from `item.type`, never a merge of the types. */
export function getFieldLevels(field: FieldDefinition, value: unknown, options: TraversalOptions): FieldLevel[];

/** The locale rule: the values of a localized field, or the value alone with a null locale. */
export function getLocaleValues(field: FieldDefinition, value: unknown, options: TraversalOptions, mode: 'read' | 'write'): Array<{ locale: string | null; value: unknown }>;

/** `Traversal::walk()`. `enter` returning false doesn't go in. */
export function walkValues(fields: readonly FieldDefinition[], values: Record<string, unknown>, visitor: { enter?(node: FieldNode): boolean | void; leave?(node: FieldNode): void; fieldsOf?(level: FieldLevel, parent: FieldNode | null): readonly FieldDefinition[] }, options: TraversalOptions, prefix?: string): void;

/** `Traversal::fields()`. */
export function walkFields(fields: readonly FieldDefinition[], visit: (field: FieldDefinition, path: string, steps: PathStep[]) => void, options: TraversalOptions, prefix?: string): void;

/** `Traversal::steps()`. Parts come from `getFieldParts()`. */
export function getPathSteps(fields: readonly FieldDefinition[], path: string, options: TraversalOptions, values?: Record<string, unknown>): PathStep[] | null;

/** The parts of a leaf value that have their own paths: those of `address` and `link`. Null: none. */
export function getFieldParts(field: FieldDefinition): readonly string[] | null;
```

The names match the PHP ones on purpose (`FieldSet`, `FieldLevel`, `FieldNode`, `PathStep`, `walk`/`walkValues`, `fields`/`walkFields`, `steps`/`getPathSteps`). `getNestedShape()` stays, and `getFieldSets()` is built on it.

They live in a module without zod, as the runtime requires, and take `blockTypeSets` so that they also work on a definition whose `typeSet` wasn't resolved into `types` (the mock backend never resolves them, so it doesn't validate the blocks of such a repeater today). Two rules that the copies disagree on are fixed there: `types` win over `fields`, as in `Repeater`; and a block whose `type` isn't one of the types has no fields, as `Repeater` answers (today `rules.ts` and the body of a block say none, the title of a block falls back to `fields`, and `localeMarks.ts` reads `fields` first).

What each walk becomes, on `v5.x` at `4110d07`. The localized early return of folkloreinc/panneau-js#557 is already fixed (folkloreinc/panneau-js#573), with its regression test. The companion decision of panneau-js, which this pull request doesn't write, holds the detail:

| Walk | Becomes |
|---|---|
| `protocol/src/rules.ts`: `checkFieldValue()`, `checkNested()`, `checkFields()` | A visitor of `walkValues()` in `write` mode; `checkFields()`' filter is its `fieldsOf()`. `checkValues()` keeps its signature. It then checks the configured locales, as the server does; today it checks the locales that are keys of the value, so a value with a stale locale is checked by the client and dropped by the server |
| `forms/src/paths.ts` (path to field) | Removed. It already has a `getPathSteps()` and a `PathStep`, internal to `@panneau/forms`, with one step per field and no values: it merges the fields of every type. The runtime's replace them, with one step per segment and the form's values. Its callers, `describe.ts` (`describePath()`) and `formatError.ts` (`useFormatRuleFailure()`), keep their signatures. A path into a part (`venue.postalCode`) gets steps too: today it gets none, and the error summary shows the raw path |
| `forms/src/localeMarks.ts` | `walkValues()` in `read` mode, stopping at localized fields as it does now |
| `forms/src/contentLocale.ts` | `walkFields()` |
| `forms/src/FormBinding.tsx`: `NESTED_TYPES` | `getFieldParts(field) !== null` |
| `forms/src/FormBinding.tsx`: `selectInvalidPaths()` | Not a copy of core's `selectErrors(…, { nested: true })`, as #557 says: it returns the paths in error under a path, and core's returns messages. Core gains `selectErrorPaths(state, path)`, on `isPathWithin()`, and the binding uses it |
| `core/src/form/form.ts`, `getDefaultValues()` (public) | `walkFields()`: the defaults of the fields of a group apply (open question 7); blocks keep getting theirs when they are added |
| `core/src/definition/form.ts`, `resolveFieldRules()` | `walkFields()` with a rebuild; not in #557 |
| `fields`: `RepeaterField` (three lookups of the block type), `compound.tsx`, `DefinitionField.tsx` | `getFieldLevels()` for the fields of a block; they keep their rendering and their paths. `LocalizedFieldEntry` keeps rendering each locale at `{path}.{locale}` |
| `forms/src/FormView.tsx`, `orderErrors()` | `getPathSteps()` for the locale of a path: it assumes the locale is the second segment, which only holds at the top |
| `lists/src/useRenderValue.tsx`, `app/src/pages/ItemPanel.tsx`, `lists/src/ItemDetails.tsx` | Left alone: they summarize a value or lay out the fields of a group, by design (decision 0065), and don't walk values |
| `protocol/src/blockTypeSets.ts`, `validate.ts` `checkFieldSettings()` | `walkFields()`; they are the definition walks, like walk 8 on the server |
| `lists/src/inline/InlineCell.tsx`, `conformance/writes.ts`: their own `startsWith` | Left alone: one comparison of two paths, not a walk |

## Tests

### The shared fixture

`@panneau/protocol` gains `traversal.json`: field definitions, values, and for each the expected visits (`path`, field name, `locale`, block `type`) in `read` and `write` modes, the expected `walkFields()` paths, and path lookups. The TypeScript tests run it against `walkValues()`, `walkFields()` and `getPathSteps()`. `tests/protocol/update.sh` copies it here, and a PHP test builds the same fields and runs it against `Traversal`. This is what makes "the same walk and the same paths" a test rather than a convention.

### The matrix

One test class with a data provider, `tests/Feature/Fields/TraversalMatrixTest.php`, over:

- **Field type:** `Text`, `Select` (multiple), `Tags`, `Embed`, `Address`, `File`, `Relation`, `Media`, `Image`, `Link` (page and file), `Group`, `Repeater` with `fields()`, `Repeater` with `types()`, `Credits`; and two fixtures outside `src`: `TestApp\Fields\Columns`, which implements `NestsFields` with the trait and extends neither `Group` nor `Repeater`, and `TestApp\Fields\Reference`, which implements `ReferencesItems` and extends neither `Relation` nor `Media`.
- **Level:** at the top; in a `Group`; in a block of a `Repeater` with types; in a `Group` in a block; in `Columns`.
- **Localized:** no; the field; a container above it.
- **Multiple:** single; multiple, for the types that have it.

Combinations a type refuses (`File` localized) are listed and skipped by the provider, not by the test. For each case, the same assertions:

1. **Rules:** the field's rules are at the expected path, and a missing required value fails at that path and no other.
2. **Extract:** an undeclared key next to the field is dropped; the field's value is kept in its declared form.
3. **Prepare:** `prepareValue()` gets the path; removing the value above it calls `prepareAbsent()` with the `*` path.
4. **Serialize:** the JSON form, the same as at the top.
5. **References:** the value is a reference, the same as at the top; five items make the same number of queries as one.
6. **Preload:** a list of the resource makes the same number of queries with 1 and 5 items.
7. **Examples:** `describe` gives the field's `example` at that place, keyed by locale when the field is localized.

The provider and assertions 1 to 4 land first, against today's code, to hold the refactoring; each later pull request adds its assertion. A case that fails on today's code is reported in its own issue and added by the pull request that fixes it.

### End to end

`tests/Feature/Http/LocalizedBlocksEndToEndTest.php`, over HTTP, checked against `openapi.json` like every feature test. A resource with `Repeater::make('blocks')->localized()->requiredLocales(['fr'])->types([…])`, whose `quote` block holds `Relation::make('author')` and `Text::make('caption')->required()`:

- `POST` without `blocks.fr`: `422` at `blocks.fr`. With an empty `blocks.en`: accepted.
- `POST` with a French block without a caption: `422` at `blocks.fr.0.caption`, and nowhere else.
- `POST` with an author the user can't view: `422` at `blocks.fr.0.author`.
- A valid `POST`, then `GET`: `blocks.fr.0.author` is `{ "id", "label" }`, an undeclared key sent in the block is gone, `blocks.en` is `[]`.
- `GET` of the list with three such items: one query for the authors.
- `PATCH` with `blocks.fr` reordered: saved in the new order, references intact.

A second resource puts the locale below: a `Repeater` that isn't localized, whose block holds `Text::make('caption')->localized()->requiredLocales(['fr'])`. The missing caption fails at `blocks.0.caption.fr`.

## Pull requests

`P` is this repository, `J` panneau-js, `F` laravel-folklore. Sizes are changed lines without tests.

| # | Pull request | Size | Needs |
|---|---|---|---|
| P0 | This decision | | |
| J0 | The companion decision in panneau-js, and the path grammar in `docs/protocol.md` | docs | P0 validated |
| J1 | `getFieldSets()`, `getFieldLevels()`, `getLocaleValues()`, `walkValues()`, `walkFields()`, `getPathSteps()`, `getFieldParts()` in `protocol/runtime`, with `traversal.json`, the API report and the list of exports of `runtime/index.test.ts`. Nothing uses them | ~350 | J0 |
| J2 | `rules.ts` on `walkValues()` | ~150, mostly removed | J1 |
| J3 | `forms`: `paths.ts`, `localeMarks.ts`, `contentLocale.ts` and `orderErrors()` on the walker; the tests with two block types sharing a field name, a localized repeater and a path into a part | ~200 | J1 |
| J4 | `selectErrorPaths()` in core; `FormBinding` uses it, `NESTED_TYPES` and `selectInvalidPaths()` removed | ~100 | J1 |
| J5 | `getDefaultValues()`, `resolveFieldRules()`, the block type lookups of `RepeaterField` and `compound.tsx`, `blockTypeSets.ts` and `checkFieldSettings()` | ~250 | J1 |
| J6 | Conformance: `runConformance()` checks the error paths of a group, of a block of each type and of a localized repeater (today only top-level `address` and `link` parts), and the mock resolves `typeSet` | ~200 | J2 |
| P1 | The two contracts, `FieldSet`, `FieldLevel`, `FieldNode`, `PathStep`, `Traversal`, the locale rule, the fixture test; `Group` and `Repeater` implement `NestsFields`. Nothing uses the traversal. The matrix provider with assertions 1 to 4 | ~500 | J1 (the fixture) |
| P2 | Serialize through the traversal; `serialize()` final | ~200 | P1 |
| P3 | Rules, extract and prepare through the traversal; `collectRules()`, `extract()`, `prepare()` final; `ValidationContext::$locale`; `Slug` and `Relation` moved to `collectNestedRules()` | ~500 | P1 |
| P4 | `ReferencesItems` on `Relation`, `Media`, `Link`; `References`; `ItemSerializer` loses its walk; preload through it | ~600, mostly moved | P2 |
| P5 | `Describe` on `fieldSets()`; `fieldsOfBlock()` removed | ~150 | P1 |
| P6 | The two fixtures outside `src`, the rest of the matrix, the end-to-end test, `docs/architecture.md`, `docs/migration.md`, the `--check` finding, this decision's status | ~300 | P2 to P5 |
| F1 | laravel-folklore#218 on the new contract: `Blocks` implements `fieldSets()` and `levels()` (types built there, `id` in `keeps`, entities read as arrays), keeps `prepareValue()` for the ids, drops its conversion and `BlockLookups` | mostly removed | P4 |

- J2 to J5 are independent of each other, and each can be released alone: none changes the protocol or a public signature (J4 adds a selector; J5 changes default values, and says so in its changelog).
- J6 needs new resources in the conformance fixtures of each backend: it lands in panneau-js, then here with the bump of `tests/protocol/VERSION`, after P3.
- P2, P3 and P5 are independent of each other. P4 needs P2 only because both touch what `ItemSerializer` receives.
- **P2 to P6 and F1 are released together**, in one alpha of each package: laravel-folklore's `Blocks` overrides `serialize()`, which P2 makes final, so the release of laravel-folklore with F1 requires that alpha, and that alpha conflicts with the earlier laravel-folklore alphas. They can merge to `v5.x` one by one; no release is tagged between P2 and P6.
- The two sides don't wait for each other after J1: the wire format doesn't change.

### Upgrade tooling

- **From 1.x.** The Rector rules and the audit write resources and calls to fields, not field classes: nothing they emit names a method that changes. P6 checks it with the upgrade fixtures, and checks the TODO texts of `ClassesToMoveByHandRector` for the removed names.
- **From an earlier alpha.** No rewrite is mechanical, so no Rector rule. `panneau:upgrade --check` gains one `manual` finding per class that extends a field and overrides `serialize()`, `extract()`, `prepare()` or `collectRules()`; or that extends `Group` or `Repeater` and overrides `serializeValue()`, `extractValue()`, `prepareValue()`, `collectNestedRules()`, `prepareAbsent()` or `fieldsOfBlock()`, or reads `$this->types`; or that calls `MediaReferences::queueMedia()` or `references()`. Each finding names the replacement of the table above.
- **Changelog.** One `Changed` entry with a "To upgrade" paragraph per row of the table that isn't "Nothing".
- **`@panneau/codemods`.** Nothing to cover: the helpers J2 to J4 remove (`forms/src/paths.ts`, `localeMarks.ts`, `contentLocale.ts`, `NESTED_TYPES`, `selectInvalidPaths()`) aren't exported by a package index, and `checkValues()`, `describePath()`, `useFormatRuleFailure()` and `getDefaultValues()` keep their signatures. J1 and J4 only add exports.

## Consequences

- A container field of a plugin gets rules, extraction, preparation, serialization, references, preloading and examples from `fieldSets()`. A field of a plugin that holds references gets them at every level from `ReferencesItems`.
- The fields a site overrides most (`serializeValue()`, `valueRules()`, `collectNestedRules()` on a leaf, `resolveUsing()`) don't change. What breaks is overriding the four whole-value methods and recursing by hand in a container: in the code we could read, only laravel-folklore's `Blocks` does.
- `Blocks` goes from five overrides that each rebuild its types to two methods that say what it holds.
- A value stored without locales in a localized field is read the same way by every field type; a `relation` or `media` in a locale named `id` works.
- `Field::serialize()` and `resolve()` need the traversal, so a field used outside a request needs the container. `Link` already reads it, for the current locale.
- The walk costs a method call and a small object per value, where containers looped directly. P2 and P4 measure the fixture list before and after.

## Alternatives rejected

- **`childFields(mixed $value): iterable` giving each child with its value and path**, as #341 sketches. A flat list of children can't say where a block starts and ends, and four purposes need that: `visibleWhen` reads the values of the level, a block is rebuilt with its `type`, an absent field is absent *in a level*, and extract drops undeclared keys *of a level*. Levels are also exactly what `Form::rules()`, `extract()` and `prepare()` already take.
- **`levels()` alone, without `fieldSets()`.** Three walks have no value: `prepareAbsent()`, the examples, and a path lookup without the item. Deriving the sets by calling `levels()` with made-up blocks is what `Describe` does today with `fieldsOfBlock(['type' => $id])`.
- **`fieldSets()` alone, with `levels()` always derived.** It would guarantee that both sides walk alike, but a consumer reads blocks from entities and collections, not arrays. The trait gives the derived version; the rule that `levels()` may only differ in how it reads is checked by the fixture for built-in fields.
- **Passing the node to the hooks** (`serializeValue(FieldNode $node)`). Cleaner, and it breaks every field type of every plugin for a name. The locale is the only thing a hook was missing; it goes on `ValidationContext`, and the path is already an argument where it matters.
- **Keeping `serialize()`, `extract()`, `prepare()` and `collectRules()` overridable.** An override would run for a field at the top and be bypassed, or run twice, for the same field in a block, which is the bug this work removes.
- **Making `Link` and `Address` containers.** Their keys have no `Field`: no `localized`, no `visibleWhen`, no definition of their own in the protocol. `Link`'s label is keyed by locale *inside* a value that isn't. Parts stay with the leaf, on both sides.
- **Generating the PHP traversal from the TypeScript one, or the reverse.** The walk is about a hundred lines on each side; a shared fixture costs less than a generator and tests what matters, the paths.
- **Folding the definition walks (8) into the traversal.** They read arrays that are already the protocol; a `Field` tree isn't available where `ResourceDescription` runs.

## Open questions

1. **A localized field inside a localized container** (`blocks.fr.0.caption.en`). Nothing forbids it today and the traversal handles it. *Recommendation:* allow it, and have the definition lint of `@panneau/protocol` warn, since a form shows two language switches for one value. Alternative: refuse it when the definition is built.
2. **The name of `MediaReferences`.** It finds any item of any resource since decision 0023, and the new contract types it. *Recommendation:* add the interface `Panneau\Contracts\Resources\References`, which `MediaReferences` implements, and type the contract with the interface; rename the class after 5.0, or never. Alternative: rename it now, with an alias for one release.
3. **`collectNestedRules()` keeps its name** although it no longer collects the rules of nested fields. *Recommendation:* keep it: every leaf with parts overrides it, and the docblock says "parts". Alternative: `collectPartRules()`, with the old name called for one release.
4. **`Traversal` and `Visitor` internal in 5.0.** *Recommendation:* internal until a second consumer needs its own visitor; the contracts are enough for containers and references. `Blocks` needs a walk for the ids of nested blocks: if F1 can't do it with `fieldSets()`, `Traversal::walk()` becomes public in the same release.
5. **Reading a value that isn't keyed by locale in a localized field.** *Recommendation:* the tolerant rule above, since three field types already do it. Alternative: strict, every value of a localized field is an object of locales, and a migration is the project's job.
6. **Resolving a list once.** `preload()` could keep the values it resolved for `serialize()`. *Recommendation:* not in this work; it changes `preload()`'s contract with `toItem()` (decision 0023), and deserves its own issue with a measure.
7. **Nested defaults on the client** (J5). *Recommendation:* apply the defaults of the fields of a group when a form is created, which is what a site that wrote `default()` there expects. It is a visible change; it could wait for 5.1.
8. **The end-to-end test of #341** reads two ways: the repeater required in one locale, or a field of a block required in one locale. *Recommendation:* both, as written above.
9. **Releasing P2 to P6 and F1 as one alpha.** *Recommendation:* yes, one alpha per package on the same day. Alternative: keep `serialize()` overridable for one alpha with a deprecation, which lets `Blocks` run twice over nested values in between.
