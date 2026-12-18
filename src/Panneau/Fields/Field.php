<?php

namespace Panneau\Fields;

use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule as LaravelRule;
use Panneau\Fields\Traversal\Traversal;
use Panneau\Fields\Traversal\Visitors\ExtractValues;
use Panneau\Fields\Traversal\Visitors\PrepareValues;
use Panneau\Fields\Traversal\Visitors\SerializeValues;
use Panneau\Forms\Condition;
use Panneau\Forms\FieldCheck;
use Panneau\Forms\FormMode;
use Panneau\Forms\RuleSet;
use Panneau\Forms\SaveContext;
use Panneau\Forms\ValidationContext;
use Panneau\Rules\PostalCode;

/**
 * A field of a resource or of an action. Each subclass is a protocol field type.
 *
 * Portable rules (`required()`, `min()`, `max()`, `pattern()`…) go into the definition, so the
 * frontend checks them too, and become Laravel rules. Each one can be limited to a mode of the
 * form, `required(mode: FormMode::Create)`: the rule then applies only when the item is created
 * (or updated), in the admin and on the server. Server-only rules are added with `rules()`.
 *
 * @phpstan-consistent-constructor
 */
abstract class Field
{
    /** @internal */
    protected ?string $label = null;

    /** @internal */
    protected ?string $help = null;

    /** @internal */
    protected ?string $placeholder = null;

    /** @internal */
    protected bool $hasDefault = false;

    /** @internal */
    protected mixed $default = null;

    /** @internal */
    protected bool $localized = false;

    /** @internal */
    protected bool $strictLocales = false;

    /** @internal */
    protected bool $readOnly = false;

    /** @internal */
    protected bool $createOnly = false;

    /** @internal */
    protected bool $updateOnly = false;

    /** @internal */
    protected bool $notInForm = false;

    /** @internal */
    protected ?Condition $visibleWhen = null;

    /**
     * The types whose items have the field, in a resource with types: ids or `ResourceType`
     * classes. Null: every type.
     *
     * @var list<string>|null
     *
     * @internal
     */
    protected ?array $onlyForTypes = null;

    /**
     * The types whose items don't have the field, as `$onlyForTypes`.
     *
     * @var list<string>|null
     *
     * @internal
     */
    protected ?array $exceptForTypes = null;

    /**
     * The ability the user needs to see the field: a Gate ability, or a closure that receives
     * the user. Null: everyone who sees the resource.
     *
     * @var string|(Closure(?Authenticatable): bool)|null
     *
     * @internal
     */
    protected string|Closure|null $seeAbility = null;

    /**
     * The ability the user needs to edit the field, as `$seeAbility`.
     *
     * @var string|(Closure(?Authenticatable): bool)|null
     *
     * @internal
     */
    protected string|Closure|null $updateAbility = null;

    /** @internal */
    protected ?string $display = null;

    /**
     * Portable rules, in their protocol form.
     *
     * @var list<array<string, mixed>>
     *
     * @internal
     */
    protected array $portableRules = [];

    /**
     * Server-only Laravel rules, or a closure that returns them.
     *
     * @var list<mixed>|(Closure(ValidationContext): list<mixed>)
     *
     * @internal
     */
    protected array|Closure $serverRules = [];

    /**
     * @var array<string, mixed>
     *
     * @internal
     */
    protected array $settings = [];

    /**
     * @var (Closure(object, Field): mixed)|null
     *
     * @internal
     */
    protected ?Closure $resolveUsing = null;

    public function __construct(protected string $name) {}

    public static function make(string $name): static
    {
        return new static($name);
    }

    /**
     * The protocol type: a built-in type, or a type provided by a plugin.
     */
    abstract public function type(): string;

    public function name(): string
    {
        return $this->name;
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function help(string $help): static
    {
        $this->help = $help;

        return $this;
    }

    public function placeholder(string $placeholder): static
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function default(mixed $value): static
    {
        $this->hasDefault = true;
        $this->default = $value;

        return $this;
    }

    /**
     * The value is an object keyed by locale (`{ "fr": "…", "en": "…" }`).
     *
     * A value read from an item that isn't keyed by a configured locale (a list, an object with
     * none of the locales, stored before the field was localized) is read as one value, without
     * a locale. With `strict`, every array is read as keyed by locale: for a field whose value
     * has a key that is also a locale (the `id` of a relation, with Indonesian), once its
     * stored values are keyed by locale.
     */
    public function localized(bool $localized = true, bool $strict = false): static
    {
        $this->localized = $localized;
        $this->strictLocales = $localized && $strict;

        return $this;
    }

    /**
     * Whether every array read from an item is keyed by locale (`localized(strict: true)`).
     *
     * @internal
     */
    public function hasStrictLocales(): bool
    {
        return $this->strictLocales;
    }

    public function isLocalized(): bool
    {
        return $this->localized;
    }

    /**
     * Whether a list can sort by this field without declaring it in its sorts: a value kept as
     * it is shown, that sorts in a meaningful order (text, numbers, dates, booleans, a choice),
     * in one locale, and not computed by `resolveUsing()`.
     */
    public function isSortable(): bool
    {
        return $this->sortsByValue() && ! $this->localized && $this->resolveUsing === null;
    }

    /**
     * Whether the values of the type sort in a meaningful order, as they are stored. Types that
     * do return true: lists sort by them when they don't declare their sorts.
     */
    protected function sortsByValue(): bool
    {
        return false;
    }

    /**
     * Shown, never saved.
     */
    public function readOnly(bool $readOnly = true): static
    {
        $this->readOnly = $readOnly;

        return $this;
    }

    /**
     * Shown only to the users who have an ability: a Gate ability (`'contests.budget.view'`), or a
     * closure that receives the user. For the others, the definition gives the field
     * `"abilities": { "view": false }`, items leave out its value, and saving ignores it
     * (panneau-js decision 0046). For the fields at the top of a resource.
     *
     * @param  string|(Closure(?Authenticatable): bool)  $ability
     */
    public function canSee(string|Closure $ability): static
    {
        $this->seeAbility = $ability;

        return $this;
    }

    /**
     * Edited only by the users who have an ability, as `canSee()`. For the others, the field is
     * read-only (`"abilities": { "update": false }`), and saving ignores its value.
     *
     * @param  string|(Closure(?Authenticatable): bool)  $ability
     */
    public function canUpdate(string|Closure $ability): static
    {
        $this->updateAbility = $ability;

        return $this;
    }

    /**
     * @internal Read by the `Authorizer`.
     *
     * @return string|(Closure(?Authenticatable): bool)|null
     */
    public function seeAbility(): string|Closure|null
    {
        return $this->seeAbility;
    }

    /**
     * @internal Read by the `Authorizer`.
     *
     * @return string|(Closure(?Authenticatable): bool)|null
     */
    public function updateAbility(): string|Closure|null
    {
        return $this->updateAbility;
    }

    /**
     * Only saved when the item is created.
     */
    public function createOnly(bool $createOnly = true): static
    {
        $this->createOnly = $createOnly;

        return $this;
    }

    /**
     * Only saved when the item is updated.
     */
    public function updateOnly(bool $updateOnly = true): static
    {
        $this->updateOnly = $updateOnly;

        return $this;
    }

    /**
     * Left out of forms, even when the layout names it: items still give its value, which lists,
     * details and references read, like the URL of a page used as `itemSubtitle()`. Never
     * validated or saved from a request (panneau-js decision 0071). For the fields at the top of a
     * resource.
     */
    public function notInForm(bool $notInForm = true): static
    {
        $this->notInForm = $notInForm;

        return $this;
    }

    public function isNotInForm(): bool
    {
        return $this->notInForm;
    }

    /**
     * Only in the items of some types, in a resource with types (panneau-js decision 0077): their
     * ids, or their `ResourceType` classes, which include the types that extend them. The
     * definition gives the field to those types, after the fields of the resource, and the items
     * of the other types don't have it. For the fields at the top of a resource.
     *
     * @param  string|list<string>  ...$types
     */
    public function onlyForTypes(string|array ...$types): static
    {
        $this->onlyForTypes = [...$this->onlyForTypes ?? [], ...self::typeList($types)];

        return $this;
    }

    /**
     * In the items of every type but some, as `onlyForTypes()`.
     *
     * @param  string|list<string>  ...$types
     */
    public function exceptForTypes(string|array ...$types): static
    {
        $this->exceptForTypes = [...$this->exceptForTypes ?? [], ...self::typeList($types)];

        return $this;
    }

    /**
     * @return list<string>|null
     */
    public function getOnlyForTypes(): ?array
    {
        return $this->onlyForTypes;
    }

    /**
     * @return list<string>|null
     */
    public function getExceptForTypes(): ?array
    {
        return $this->exceptForTypes;
    }

    /**
     * @param  array<int, string|list<string>>  $types
     * @return list<string>
     */
    private static function typeList(array $types): array
    {
        $list = [];
        foreach ($types as $type) {
            array_push($list, ...(is_array($type) ? $type : [$type]));
        }

        return array_values(array_unique($list));
    }

    /**
     * Shows the field only when a condition on the other values is true. Hidden fields are
     * neither validated nor saved.
     *
     * @param  Condition|array<string, mixed>  $condition
     */
    public function visibleWhen(Condition|array $condition): static
    {
        $this->visibleWhen = $condition instanceof Condition ? $condition : Condition::fromArray($condition);

        return $this;
    }

    /**
     * How the value is displayed in lists, when it differs from the type's default.
     */
    public function display(string $display): static
    {
        $this->display = $display;

        return $this;
    }

    /**
     * Settings passed as is to the frontend.
     *
     * @param  array<string, mixed>  $settings
     */
    public function settings(array $settings): static
    {
        $this->settings = array_merge($this->settings, $settings);

        return $this;
    }

    /**
     * Reads the value from the item with a closure, instead of the property of the same name.
     *
     * @param  Closure(object, Field): mixed  $resolve
     */
    public function resolveUsing(Closure $resolve): static
    {
        $this->resolveUsing = $resolve;

        return $this;
    }

    /**
     * Whether `resolveUsing()` reads the value, rather than the property of the field's name.
     */
    public function isComputed(): bool
    {
        return $this->resolveUsing !== null;
    }

    /**
     * Required, in every mode, or only to create (or update) the item with `mode`. In the other
     * mode, the field can be left empty. A localized field is required in every locale.
     */
    public function required(?string $message = null, ?FormMode $mode = null): static
    {
        return $this->rule('required', message: $message, mode: $mode);
    }

    /**
     * Required in some locales only, for a localized field: the other locales can be left empty,
     * for content that only has its main locale. It replaces `required()`, in every mode or in
     * `mode`. The definition sends the locales in the rule (`{ "rule": "required", "locales":
     * ["fr"] }`), so that clients mark those inputs only. A field that isn't localized is simply
     * required.
     *
     * @param  list<string>  $locales
     */
    public function requiredLocales(array $locales, ?string $message = null, ?FormMode $mode = null): static
    {
        return $this->rule('required', message: $message, extra: ['locales' => array_values(array_unique($locales))], mode: $mode);
    }

    /**
     * Whether the field is required in a mode. Without a mode: in every mode.
     */
    public function isRequired(?FormMode $mode = null): bool
    {
        if ($mode !== null) {
            return $this->hasRule('required', $mode);
        }

        return $this->hasRule('required', FormMode::Create) && $this->hasRule('required', FormMode::Update);
    }

    /**
     * Whether a localized field is required in a locale, in a mode. Without a mode: in every
     * mode. A `required` rule without `locales` requires every locale.
     */
    public function isRequiredIn(string $locale, ?FormMode $mode = null): bool
    {
        if ($mode === null) {
            return $this->isRequiredIn($locale, FormMode::Create) && $this->isRequiredIn($locale, FormMode::Update);
        }
        foreach ($this->portableRules as $rule) {
            if ($rule['rule'] === 'required' && self::appliesIn($rule, $mode)
                && (! is_array($rule['locales'] ?? null) || in_array($locale, $rule['locales'], true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a localized field is required in one of the locales of a form: its value, the
     * object of its locales, is then required.
     *
     * @param  list<string>  $locales
     */
    protected function isRequiredInAny(array $locales, FormMode $mode): bool
    {
        foreach ($locales as $locale) {
            if ($this->isRequiredIn($locale, $mode)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Minimum: the value of a number, the length of a text or an array, the amount of a `Money`
     * in minor units.
     */
    public function min(int|float $value, ?string $message = null, ?FormMode $mode = null): static
    {
        return $this->rule('min', $value, $message, mode: $mode);
    }

    /**
     * Maximum: the value of a number, the length of a text or an array, the amount of a `Money`
     * in minor units.
     */
    public function max(int|float $value, ?string $message = null, ?FormMode $mode = null): static
    {
        return $this->rule('max', $value, $message, mode: $mode);
    }

    /**
     * A regular expression, in the JavaScript syntax without delimiters (`^[a-z]+$`).
     */
    public function pattern(string $pattern, ?string $flags = null, ?string $message = null, ?FormMode $mode = null): static
    {
        return $this->rule('pattern', $pattern, $message, $flags !== null ? ['flags' => $flags] : [], $mode);
    }

    /**
     * @param  array<array-key, string|int|float|bool>  $values
     */
    public function in(array $values, ?string $message = null, ?FormMode $mode = null): static
    {
        return $this->rule('in', array_values($values), $message, mode: $mode);
    }

    /**
     * Before a date (ISO 8601), or before the value of another field: `before(field: 'end')`.
     */
    public function before(?string $date = null, ?string $field = null, ?string $message = null, ?FormMode $mode = null): static
    {
        return $this->rule('before', $field !== null ? ['field' => $field] : $date, $message, mode: $mode);
    }

    /**
     * After a date (ISO 8601), or after the value of another field: `after(field: 'start')`.
     */
    public function after(?string $date = null, ?string $field = null, ?string $message = null, ?FormMode $mode = null): static
    {
        return $this->rule('after', $field !== null ? ['field' => $field] : $date, $message, mode: $mode);
    }

    /**
     * On or before a date (ISO 8601), or on or before the value of another field:
     * `beforeOrEqual(field: 'end')`.
     */
    public function beforeOrEqual(?string $date = null, ?string $field = null, ?string $message = null, ?FormMode $mode = null): static
    {
        return $this->rule('beforeOrEqual', $field !== null ? ['field' => $field] : $date, $message, mode: $mode);
    }

    /**
     * On or after a date (ISO 8601), or on or after the value of another field:
     * `afterOrEqual(field: 'start')`.
     */
    public function afterOrEqual(?string $date = null, ?string $field = null, ?string $message = null, ?FormMode $mode = null): static
    {
        return $this->rule('afterOrEqual', $field !== null ? ['field' => $field] : $date, $message, mode: $mode);
    }

    /**
     * The other fields of the same object that the portable rules read: `after(field: 'start')`,
     * `postalCode(field: 'country')`.
     *
     * @internal
     *
     * @return list<string>
     */
    final public function referencedFields(): array
    {
        $names = [];
        foreach ($this->portableRules as $rule) {
            $value = $rule['value'] ?? null;
            if (is_array($value) && is_string($value['field'] ?? null)) {
                $names[] = $value['field'];
            }
        }

        return $names;
    }

    /**
     * Server-only Laravel rules, such as uniqueness. A closure receives the validation context,
     * with the item being updated.
     *
     * @param  list<mixed>|(Closure(ValidationContext): list<mixed>)  $rules
     */
    public function rules(array|Closure $rules): static
    {
        $this->serverRules = $rules;

        return $this;
    }

    /**
     * Adds a portable rule, in every mode or in one. It replaces the rule of the same name that
     * applies in the same modes.
     *
     * @param  array<string, mixed>  $extra
     */
    protected function rule(string $rule, mixed $value = null, ?string $message = null, array $extra = [], ?FormMode $mode = null): static
    {
        $this->removeRule($rule, $mode);
        $definition = ['rule' => $rule];
        if ($value !== null) {
            $definition['value'] = $value;
        }
        $definition = array_merge($definition, $extra);
        if ($mode !== null) {
            $definition['mode'] = $mode->value;
        }
        if ($message !== null) {
            $definition['message'] = $message;
        }
        $this->portableRules[] = $definition;

        return $this;
    }

    /**
     * Removes a portable rule: those that apply in a mode, or all of them without a mode.
     */
    protected function removeRule(string $rule, ?FormMode $mode = null): static
    {
        $this->portableRules = array_values(array_filter(
            $this->portableRules,
            fn (array $existing): bool => $existing['rule'] !== $rule || ($mode !== null && ! self::appliesIn($existing, $mode)),
        ));

        return $this;
    }

    /**
     * Whether the field has a portable rule: in a mode, or in any mode without one.
     */
    protected function hasRule(string $rule, ?FormMode $mode = null): bool
    {
        foreach ($this->portableRules as $existing) {
            if ($existing['rule'] === $rule && ($mode === null || self::appliesIn($existing, $mode))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a portable rule applies in a mode: it has no `mode`, or this one.
     *
     * @param  array<string, mixed>  $rule
     */
    private static function appliesIn(array $rule, FormMode $mode): bool
    {
        return ! isset($rule['mode']) || $rule['mode'] === $mode->value;
    }

    /**
     * Whether the field is saved in this mode.
     */
    public function isEditable(FormMode $mode): bool
    {
        return ! $this->readOnly
            && ! $this->notInForm
            && ! ($mode === FormMode::Create && $this->updateOnly)
            && ! ($mode === FormMode::Update && $this->createOnly);
    }

    /**
     * Whether the field is visible, given the values at its level.
     *
     * @param  array<array-key, mixed>  $values
     */
    public function isVisible(array $values): bool
    {
        return $this->visibleWhen === null || $this->visibleWhen->evaluate($values);
    }

    /**
     * The condition that shows the field, if any.
     */
    public function getVisibleWhen(): ?Condition
    {
        return $this->visibleWhen;
    }

    /**
     * Reads the field's value from an item.
     */
    public function resolve(object $item): mixed
    {
        return $this->serialize($this->readValue($item));
    }

    /**
     * The raw value of the field in an item, before `serialize()`: what the closure of
     * `resolveUsing()` returns, or the property of the field's name. A field that keeps its value
     * elsewhere in the item overrides it; `resolve()` and the checks of stored references read it.
     */
    protected function readValue(object $item): mixed
    {
        return $this->resolveUsing !== null
            ? ($this->resolveUsing)($item, $this)
            : data_get($item, $this->name);
    }

    /**
     * Turns a value read from an item into its JSON form, through the traversal of nested fields
     * (decision 0034): each locale of a localized field, and each value of the fields it holds.
     * A field type changes the form of one value in `serializeValue()`.
     */
    final public function serialize(mixed $value): mixed
    {
        return Traversal::current()->value($this, $value, new SerializeValues(
            static fn (Field $field, mixed $value): mixed => $field->serializeValue($value),
        ));
    }

    /**
     * Turns one value (one locale of a localized field) into its JSON form. The value of a
     * field that holds fields (`NestsFields`) is rebuilt from them, already serialized.
     */
    protected function serializeValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        return $value;
    }

    /**
     * An example of a value that isn't a plain scalar, exactly as saving accepts it: the
     * `example` of the field that the `describe` tool gives agents. Null: none.
     */
    public function example(): mixed
    {
        return null;
    }

    /**
     * The field in the protocol's definition. A type adds its own properties in
     * `typeDefinition()`.
     *
     * @return array<string, mixed>
     */
    final public function toDefinition(): array
    {
        $definition = ['name' => $this->name, 'type' => $this->type()];
        foreach (['label', 'help', 'placeholder', 'display'] as $property) {
            if ($this->{$property} !== null) {
                $definition[$property] = $this->{$property};
            }
        }
        if ($this->hasDefault) {
            $definition['default'] = $this->default;
        }
        foreach (['localized', 'readOnly', 'createOnly', 'updateOnly', 'notInForm'] as $property) {
            if ($this->{$property} === true) {
                $definition[$property] = true;
            }
        }
        if (count($this->portableRules) > 0) {
            $definition['rules'] = $this->portableRules;
        }
        if ($this->visibleWhen !== null) {
            $definition['visibleWhen'] = $this->visibleWhen->toArray();
        }
        $definition = array_merge($definition, $this->typeDefinition());
        // A type can leave out rules (`typeDefinition()`): no `rules` rather than an empty list
        if (($definition['rules'] ?? null) === []) {
            unset($definition['rules']);
        }
        if ($this->hasCheck()) {
            $definition['check'] = true;
        }
        // The settings of the type, under those set with `settings()`
        $settings = [...$definition['settings'] ?? [], ...$this->settings];
        unset($definition['settings']);
        if (count($settings) > 0) {
            $definition['settings'] = $settings;
        }

        return $definition;
    }

    /**
     * Properties of the definition specific to the type: `options`, `multiple`, `resource`…
     * They replace the common ones of the same name, except `settings`, which are merged under
     * those set with `settings()`.
     *
     * @return array<string, mixed>
     */
    protected function typeDefinition(): array
    {
        return [];
    }

    /**
     * Whether the field checks its value with the backend as it is typed (`check` in the
     * definition), through `POST /resources/{resource}/fields/{field}/check`. Only fields at the
     * top of a resource check.
     */
    public function hasCheck(): bool
    {
        return false;
    }

    /**
     * Answers the check of a value, for a field with `check`: the protocol's
     * `FieldCheckResponse` (`available`, `suggestion`, `prefix`, `url`, `disabled`). It isn't
     * authoritative: saving still validates the value.
     *
     * @return array<string, mixed>
     */
    public function check(FieldCheck $check): array
    {
        return ['available' => true];
    }

    /**
     * Adds the Laravel rules of one value of the field at a path: its value, or that of one
     * locale (`$context->locale`) of a localized field. The traversal of nested fields calls it
     * for each value, then goes into the fields the value holds (decision 0034). A field type
     * adds its rules in `valueRules()` and `collectNestedRules()`.
     *
     * @param  array<array-key, mixed>  $siblings  The values at the field's level.
     */
    final public function collectRules(RuleSet $rules, string $path, mixed $value, array $siblings, string $prefix, ValidationContext $context): void
    {
        $label = $this->label ?? str_replace('_', ' ', $this->name);
        $locale = $this->localized ? $context->locale : null;
        $rules->attribute($path, $locale !== null ? $label.' ('.$locale.')' : $label);
        $required = $locale !== null ? $this->isRequiredIn($locale, $context->mode) : $this->isRequired($context->mode);
        $rules->add($path, [
            $required ? 'required' : 'nullable',
            ...$this->valueRules($context),
            ...$this->portableLaravelRules($rules, $path, $prefix, $context->mode),
            // Those of a localized field are on the object of its locales
            ...($locale === null ? $this->serverRulesIn($context) : []),
        ]);
        $this->collectNestedRules($rules, $path, $value, $context);
    }

    /**
     * Adds the rules of the object of locales of a localized field: required when a locale is,
     * with the server rules of `rules()`.
     *
     * @internal
     */
    final public function collectLocalesRules(RuleSet $rules, string $path, ValidationContext $context): void
    {
        $rules->attribute($path, $this->label ?? str_replace('_', ' ', $this->name));
        $rules->add($path, [$this->isRequiredInAny($context->locales, $context->mode) ? 'required' : 'nullable', 'array', ...$this->serverRulesIn($context)]);
    }

    /**
     * @return list<mixed>
     */
    private function serverRulesIn(ValidationContext $context): array
    {
        return $this->serverRules instanceof Closure ? ($this->serverRules)($context) : $this->serverRules;
    }

    /**
     * The Laravel rules of the type, for one value: `string`, `numeric`, `array`…
     *
     * @return list<mixed>
     */
    protected function valueRules(ValidationContext $context): array
    {
        return [];
    }

    /**
     * Adds the rules of the parts of one value that aren't fields: the entries of a list
     * (`{path}.*`), the city of an address (`{path}.city`), the ids of a relation… It is called
     * for the value of each locale of a localized field, with the locale in `$context->locale`.
     * The rules of the fields a value holds are the traversal's.
     */
    protected function collectNestedRules(RuleSet $rules, string $path, mixed $value, ValidationContext $context): void {}

    /**
     * Whether the item being updated already stores a reference at the place of a value: the
     * id of a related item or a media, at the value's path, where the indices of blocks and of
     * the entries of a list are `*` (a block can move, a list can be reordered). A stored entry
     * that names another resource doesn't count. Validation checks such a reference within the
     * scope of its resource, but doesn't ask whether the user may view it, so that a value the
     * user can't view doesn't stop the save of an item that keeps it.
     *
     * @internal
     */
    protected function storesReference(ValidationContext $context, string $path, string $id, ?string $resource = null): bool
    {
        if ($context->item === null) {
            return false;
        }
        $segments = array_map(fn (string $segment): string => ctype_digit($segment) ? '*' : $segment, explode('.', $path));
        if ($segments[0] === $this->name) {
            $value = $this->readValue($context->item);
            $stored = count($segments) > 1 ? data_get($value, implode('.', array_slice($segments, 1))) : $value;
        } else {
            $stored = data_get($context->item, implode('.', $segments));
        }

        return in_array($id, $this->referencedIds($stored, $resource), true);
    }

    /**
     * One part of a stored value as `storesReference()` reads it: as it is. The `media` field
     * reads it with its `MediaValueReader`, so that an object of the app is the media it holds.
     *
     * @internal
     */
    protected function readStoredReference(mixed $value): mixed
    {
        return $value;
    }

    /**
     * The ids that a stored value references: ids, objects with an `id` (an entity, a model, a
     * reference), and lists or locales of them, each read by `readStoredReference()` first.
     *
     * @return list<string>
     */
    private function referencedIds(mixed $value, ?string $resource): array
    {
        $value = $this->readStoredReference($value);
        if (is_int($value) || is_string($value) && $value !== '') {
            return [(string) $value];
        }
        $isEntry = is_array($value) ? array_key_exists('id', $value) : is_object($value) && ! is_iterable($value);
        if ($isEntry) {
            $named = data_get($value, 'resource');
            if (is_string($named) && $resource !== null && $named !== $resource) {
                return [];
            }
            $id = data_get($value, 'id');
            if (is_int($id) || is_string($id) && $id !== '') {
                return [(string) $id];
            }
            if (is_object($id) && ! is_iterable($id)) {
                // `{ "id": <item>, "transform" }`: the item of a stored reference
                return $this->referencedIds($id, $resource);
            }
            if ($value instanceof \stdClass) {
                // The locales of a value decoded from JSON
                return $this->referencedIds(get_object_vars($value), $resource);
            }

            return [];
        }
        if (is_iterable($value)) {
            $ids = [];
            foreach ($value as $entry) {
                array_push($ids, ...$this->referencedIds($entry, $resource));
            }

            return $ids;
        }

        return [];
    }

    /**
     * The portable rules, as Laravel rules: those that apply in a mode, or all of them.
     *
     * @return list<mixed>
     */
    private function portableLaravelRules(RuleSet $rules, string $path, string $prefix, ?FormMode $mode = null): array
    {
        $laravel = [];
        foreach ($this->portableRules as $rule) {
            if ($mode !== null && ! self::appliesIn($rule, $mode)) {
                continue;
            }
            $converted = $this->toLaravelRule($rule, $prefix);
            if ($converted === null) {
                continue;
            }
            [$name, $laravelRule] = $converted;
            if ($name !== 'required') {
                $laravel[] = $laravelRule;
            }
            if (isset($rule['message']) && is_string($rule['message'])) {
                $rules->message($path, $name, $rule['message']);
            }
        }

        return $laravel;
    }

    /**
     * Converts one portable rule to a Laravel rule, with the name of the Laravel rule (for its
     * message). Returns null for rules the server doesn't check this way.
     *
     * @param  array<string, mixed>  $rule
     * @return array{string, mixed}|null
     */
    protected function toLaravelRule(array $rule, string $prefix): ?array
    {
        $value = $rule['value'] ?? null;

        return match ($rule['rule']) {
            'required' => ['required', 'required'],
            'min', 'max' => is_int($value) || is_float($value) ? [$rule['rule'], $rule['rule'].':'.$value] : null,
            'pattern' => is_string($value) ? ['regex', 'regex:'.self::regex($value, is_string($rule['flags'] ?? null) ? $rule['flags'] : '')] : null,
            'email' => ['email', 'email'],
            'url' => ['url', 'url'],
            // An object or an array: what a JSON value decodes to
            'json' => ['array', 'array'],
            // An international phone number in E.164, with an extension when the rule allows one
            'tel' => ['regex', 'regex:'.(($rule['extension'] ?? false) === true ? Tel::E164_EXTENSION : Tel::E164)],
            'in' => is_array($value) ? ['in', LaravelRule::in($value)] : null,
            // A postal code of a country: a code, or another field of the form
            'postalCode' => match (true) {
                is_string($value) => ['postal_code', new PostalCode(country: $value)],
                is_array($value) && is_string($value['field'] ?? null) => ['postal_code', new PostalCode(countryPath: $prefix.$value['field'])],
                default => ['postal_code', new PostalCode],
            },
            'before', 'after', 'beforeOrEqual', 'afterOrEqual' => match (true) {
                is_string($value) => [Str::snake($rule['rule']), Str::snake($rule['rule']).':'.$value],
                is_array($value) && is_string($value['field'] ?? null) => [Str::snake($rule['rule']), Str::snake($rule['rule']).':'.$prefix.$value['field']],
                default => null,
            },
            default => null,
        };
    }

    /**
     * Converts a JavaScript regular expression to a PCRE pattern with delimiters.
     *
     * @internal
     */
    protected static function regex(string $pattern, string $flags = ''): string
    {
        $escaped = preg_replace('#(?<!\\\\)/#', '\\/', $pattern) ?? $pattern;
        $modifiers = implode('', array_intersect(str_split($flags), ['i', 'm', 's']));

        return '/'.$escaped.'/u'.$modifiers;
    }

    /**
     * Whether a validated value is left out of the values saved, so that the repository keeps
     * the current one: a password left empty, or the empty value of a write-only text.
     */
    public function omits(mixed $value, ValidationContext $context): bool
    {
        return false;
    }

    /**
     * Keeps the declared part of a validated value, through the traversal of nested fields: the
     * configured locales of a localized field, the declared fields of a group or a block. A
     * field type keeps the declared part of one value in `extractValue()`.
     */
    final public function extract(mixed $value, ValidationContext $context): mixed
    {
        return (new Traversal($context->locales))->value($this, $value, new ExtractValues(self::extractsValue(), $context));
    }

    /**
     * @internal
     *
     * @return Closure(Field, mixed, ValidationContext): mixed
     */
    final public static function extractsValue(): Closure
    {
        return static fn (Field $field, mixed $value, ValidationContext $context): mixed => $field->extractValue($value, $context);
    }

    /**
     * Keeps the declared part of one value (one locale of a localized field). The value of a
     * field that holds fields is rebuilt from the declared ones.
     */
    protected function extractValue(mixed $value, ValidationContext $context): mixed
    {
        return $value;
    }

    /**
     * Whether the repository receives the value. A field that keeps its value elsewhere (the
     * roles of a user) returns false: it saves it from `prepare()`, once the item is saved, and
     * reads it with `resolveUsing()`.
     */
    public function isStored(): bool
    {
        return true;
    }

    /**
     * Turns a validated value into the value the repository receives. Called once the values
     * are valid, before the `creating` and `updating` hooks. Most fields keep the value as is;
     * a field that keeps something outside the item (a file field stores its files) does it
     * here, and registers with the context what to do once the item is saved, or if the save
     * fails.
     *
     * @param  string  $path  The dot path of the value (`blocks.2.file`).
     */
    final public function prepare(mixed $value, string $path, SaveContext $context): mixed
    {
        // The validated value says which locales it has: none are needed to read it
        $traversal = new Traversal([]);

        return $traversal->value($this, $value, new PrepareValues(self::preparesValue(), $context, $traversal), $path);
    }

    /**
     * @internal
     *
     * @return Closure(Field, mixed, string, SaveContext): mixed
     */
    final public static function preparesValue(): Closure
    {
        return static fn (Field $field, mixed $value, string $path, SaveContext $context): mixed => $field->prepareValue($field->emptiedList($value), $path, $context);
    }

    /**
     * Whether the value of the field is a list (blocks, multiple values): `null` is then stored
     * as `[]`. A multipart request can't send an empty list: `@panneau/data` sends `''`, which
     * Laravel turns into `null`, so a list emptied in a form with a file is stored as a JSON body
     * stores it.
     */
    protected function holdsList(): bool
    {
        return false;
    }

    /**
     * `null` as an empty list, for a field that holds a list.
     */
    private function emptiedList(mixed $value): mixed
    {
        return $value === null && $this->holdsList() ? [] : $value;
    }

    /**
     * Prepares one value (one locale of a localized field). The value of a field that holds
     * fields is rebuilt from them, already prepared.
     */
    protected function prepareValue(mixed $value, string $path, SaveContext $context): mixed
    {
        return $value;
    }

    /**
     * Called when a group or a list of blocks is saved whole without a value for this field:
     * its previous value at that path is gone. In a list of blocks, the path has a `*` for the
     * index of the block (`blocks.*.file`), and for a locale that isn't known
     * (`blocks.*.*.file`). The traversal calls it on every field under the value.
     */
    public function prepareAbsent(string $path, SaveContext $context): void {}
}
