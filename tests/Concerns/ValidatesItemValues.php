<?php

namespace Panneau\Tests\Concerns;

use Illuminate\Routing\Events\ResponsePrepared;
use Illuminate\Routing\Route;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Panneau\Definition\DefinitionBuilder;
use Panneau\Fields\Field;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;
use Panneau\Resources\ResourceType;
use PHPUnit\Framework\Assert;

/**
 * Checks the values of items against the definition, field by field (#344): the schema
 * `Item` of openapi.json lets any value through, so the shape of each value is checked here
 * from the field that gives it: its `type`, `localized` and `multiple`, recursively in groups,
 * repeaters and blocks, in every locale.
 */
trait ValidatesItemValues
{
    use ValidatesProtocol;

    /**
     * The value schemas of openapi.json, by field type.
     */
    private const VALUE_COMPONENTS = [
        'media' => 'MediaReference',
        'image' => 'MediaReference',
        'file' => 'StoredFile',
        'link' => 'LinkValue',
        'embed' => 'EmbedValue',
        'location' => 'LocationValue',
        'address' => 'AddressValue',
        'daterange' => 'DateRangeValue',
        'money' => 'MoneyValue',
    ];

    /**
     * Types whose value is a string.
     */
    private const STRING_TYPES = ['text', 'textarea', 'email', 'url', 'password', 'slug', 'color', 'tel', 'region', 'country', 'date', 'time', 'datetime', 'richtext'];

    /**
     * Types whose value is a number.
     */
    private const NUMBER_TYPES = ['number', 'range', 'duration'];

    /**
     * A reference to a related item, the value of a `relation` field in items: its id, the value
     * of the related resource's `itemTitle` as `label`, and of its `itemSubtitle` as
     * `description`. The protocol has no component for it yet.
     */
    private const RELATED_ITEM_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'id' => ['type' => 'string', 'minLength' => 1],
            'label' => ['type' => ['string', 'null']],
            'description' => ['type' => 'string'],
        ],
        'required' => ['id'],
        'additionalProperties' => false,
    ];

    /**
     * The definitions of the resources whose items a request of the API returns, built while
     * the request is handled: with its panel, and from the fields it built already, so that
     * tests that count what a request builds don't count this.
     *
     * @var array{locales: list<string>, resources: list<array<string, mixed>>}|null
     */
    private ?array $itemDefinitions = null;

    private bool $capturesItemDefinitions = false;

    /**
     * The application whose events have the listener that builds them.
     */
    private ?int $itemDefinitionsListener = null;

    /**
     * Builds the definitions that the items of the response will be checked against, when the
     * request is handled.
     */
    protected function captureItemDefinitions(): void
    {
        $this->itemDefinitions = null;
        $this->capturesItemDefinitions = true;
        if ($this->itemDefinitionsListener === spl_object_id($this->app)) {
            return;
        }
        $this->itemDefinitionsListener = spl_object_id($this->app);
        // When the route answered, before Panneau forgets what the request built (RequestHandled)
        $this->app->make('events')->listen(ResponsePrepared::class, function (ResponsePrepared $event): void {
            if (! $this->capturesItemDefinitions) {
                return;
            }
            // The first request only: not those a request makes itself
            $this->capturesItemDefinitions = false;
            $route = $event->request->route();
            $resource = $route instanceof Route ? $route->parameter('resource') : null;
            $registry = $this->app->make(ResourceRegistry::class);
            $resources = is_string($resource) ? array_filter([$registry->find($resource)]) : $registry->all();
            $this->itemDefinitions = [
                'locales' => $this->app->make(DefinitionBuilder::class)->locales(),
                'resources' => array_values(array_map(self::resourceDefinition(...), $resources)),
            ];
        });
    }

    /**
     * What the values of a resource's items depend on: its kind, its fields and its types.
     *
     * @return array<string, mixed>
     */
    private static function resourceDefinition(Resource $resource): array
    {
        return [
            'id' => $resource->id(),
            'kind' => $resource->kind(),
            'fields' => array_map(fn (Field $field): array => $field->toDefinition(), $resource->allFields()),
            'types' => array_map(fn (ResourceType $type): array => [
                'id' => $type->id(),
                'fields' => array_map(fn (Field $field): array => $field->toDefinition(), $resource->fieldsOfType($type)),
            ], $resource->resourceTypes()),
        ];
    }

    /**
     * Checks the items of a response of the API, by its operation: lists, items, the current
     * item of a version conflict, and the results of the search.
     *
     * @param  array<string, string>  $parameters  the parameters of the operation's path
     */
    protected function assertItemsOfResponseMatchDefinition(string $method, string $template, array $parameters, mixed $body): void
    {
        $definition = $this->itemDefinitions;
        $this->itemDefinitions = null;
        // A version conflict (412) gives the current item
        if (is_array($body) && is_array($body['current'] ?? null) && $template === '/resources/{resource}/{id}') {
            $body = ['data' => $body['current']];
        }
        if (! is_array($body) || ! array_key_exists('data', $body)) {
            return;
        }
        $label = sprintf('%s %s', strtoupper($method), $template);
        $items = match (true) {
            $template === '/resources/{resource}' && $method === 'get' => [$parameters['resource'] => $body['data']],
            $template === '/resources/{resource}',
            $template === '/resources/{resource}/{id}',
            $template === '/resources/{resource}/{id}/duplicate' => [$parameters['resource'] => [$body['data']]],
            $template === '/search' => array_column($body['data'], 'items', 'resource'),
            default => [],
        };
        if ($items === []) {
            return;
        }
        Assert::assertNotNull($definition, sprintf('%s: the definition of its items was not built.', $label));
        foreach ($items as $resource => $list) {
            foreach ($list as $index => $item) {
                $this->assertItemMatchesDefinition($definition, (string) $resource, $item, sprintf('%s: %s[%d]', $label, $resource, $index));
            }
        }
    }

    /**
     * Checks the values of an item of a resource against the definition.
     *
     * @param  array<string, mixed>  $definition
     */
    protected function assertItemMatchesDefinition(array $definition, string $resourceId, mixed $item, string $label = 'item'): void
    {
        $resource = null;
        foreach ($definition['resources'] as $candidate) {
            if ($candidate['id'] === $resourceId) {
                $resource = $candidate;
            }
        }
        Assert::assertNotNull($resource, sprintf('%s: no resource %s in the definition.', $label, $resourceId));
        Assert::assertIsArray($item, sprintf('%s: an item is an object.', $label));
        $fields = $resource['fields'];
        // In a resource without types, `type` can be the value of a field
        if (isset($item['type']) && ($resource['types'] ?? []) !== []) {
            $type = array_values(array_filter($resource['types'], fn (array $type): bool => $type['id'] === $item['type']));
            Assert::assertCount(1, $type, sprintf('%s: no type %s in resource %s.', $label, json_encode($item['type']), $resourceId));
            $fields = [...$fields, ...($type[0]['fields'] ?? [])];
        }
        // The values of fields only: `toItem()` of a resource or a type can add others
        // (docs/architecture.md), which the protocol leaves to the clients that know them
        $this->assertValuesMatchFields($definition, $fields, $item, $label, othersAllowed: true);
    }

    /**
     * Checks an object of values against the fields that give them: every value has the shape
     * of its field, and in a group or a block, every value is a field's. A field without a value
     * is fine: an item has the fields asked for, and the fields the user can view.
     *
     * @param  array<string, mixed>  $definition
     * @param  list<array<string, mixed>>  $fields
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $properties  properties that aren't values of fields
     */
    private function assertValuesMatchFields(array $definition, array $fields, array $values, string $path, array $properties = [], bool $othersAllowed = false): void
    {
        Assert::assertFalse(array_is_list($values) && $values !== [], sprintf('%s: an object of values, not a list.', $path));
        $byName = array_column($fields, null, 'name');
        foreach ($values as $name => $value) {
            if (in_array($name, $properties, true) || ($othersAllowed && ! isset($byName[$name]))) {
                continue;
            }
            Assert::assertArrayHasKey($name, $byName, sprintf('%s.%s: a value of no field.', $path, $name));
            $this->assertFieldValue($definition, $byName[$name], $value, $path.'.'.$name);
        }
    }

    /**
     * Checks the value of a field: an object keyed by locale when the field is localized.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $field
     */
    private function assertFieldValue(array $definition, array $field, mixed $value, string $path): void
    {
        if (($field['localized'] ?? false) !== true || $value === null) {
            $this->assertLocaleValue($definition, $field, $value, $path);

            return;
        }
        Assert::assertTrue(is_array($value) && ($value === [] || ! array_is_list($value)), sprintf('%s: a localized value is an object keyed by locale, got %s.', $path, self::excerpt($value)));
        foreach ($value as $locale => $localeValue) {
            Assert::assertContains((string) $locale, $definition['locales'], sprintf('%s: %s is not a locale of the definition.', $path, $locale));
            $this->assertLocaleValue($definition, $field, $localeValue, $path.'.'.$locale);
        }
    }

    /**
     * Checks the value of a field in one locale: a list with `multiple`, except for the types
     * whose value is a list already.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $field
     */
    private function assertLocaleValue(array $definition, array $field, mixed $value, string $path): void
    {
        if ($value === null) {
            return;
        }
        $type = $field['type'];
        $isList = ($field['multiple'] ?? false) === true || in_array($type, ['repeater', 'tags'], true);
        if (! $isList) {
            $this->assertSingleValue($definition, $field, $value, $path);

            return;
        }
        Assert::assertTrue(is_array($value) && array_is_list($value), sprintf('%s: a %s value is a list, got %s.', $path, $type, self::excerpt($value)));
        foreach ($value as $index => $one) {
            $this->assertSingleValue($definition, $field, $one, $path.'.'.$index);
        }
    }

    /**
     * Checks one value of a field, by its type.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $field
     */
    private function assertSingleValue(array $definition, array $field, mixed $value, string $path): void
    {
        $type = $field['type'];
        $message = fn (string $expected): string => sprintf('%s: a %s value is %s, got %s.', $path, $type, $expected, self::excerpt($value));
        if ($type === 'repeater') {
            $this->assertBlock($definition, $field, $value, $path);
        } elseif (isset($field['fields']) && is_array($field['fields'])) {
            // A group, or a compound field of a plugin (panneau-js decision 0065)
            Assert::assertIsArray($value, $message('an object'));
            $this->assertValuesMatchFields($definition, $field['fields'], $value, $path);
        } elseif ($type === 'relation') {
            $this->assertMatchesInlineSchema($value, self::RELATED_ITEM_SCHEMA, $message('a reference to the related item, { id, label, description }'));
        } elseif (isset(self::VALUE_COMPONENTS[$type])) {
            $this->assertMatchesSchema($value, 'https://github.com/folkloreinc/panneau-js/blob/v5.x/packages/protocol/schema/openapi.json#/components/schemas/'.self::VALUE_COMPONENTS[$type], $message(self::VALUE_COMPONENTS[$type]));
        } elseif (in_array($type, self::STRING_TYPES, true) || $type === 'tags') {
            Assert::assertIsString($value, $message('a string'));
        } elseif (in_array($type, self::NUMBER_TYPES, true)) {
            Assert::assertTrue(is_int($value) || is_float($value), $message('a number'));
            if ($type === 'duration') {
                Assert::assertIsInt($value, $message('a whole number'));
            }
        } elseif ($type === 'boolean') {
            Assert::assertIsBool($value, $message('a boolean'));
        } elseif ($type === 'select') {
            Assert::assertTrue(is_scalar($value), $message('the value of an option'));
        } elseif ($type === 'json') {
            Assert::assertIsArray($value, $message('an object or an array'));
        }
        // Types of plugins without fields: their values are theirs
    }

    /**
     * Checks an item of a repeater: the values of its fields, or of its block type's.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<string, mixed>  $field
     */
    private function assertBlock(array $definition, array $field, mixed $value, string $path): void
    {
        Assert::assertIsArray($value, sprintf('%s: an item of a repeater is an object, got %s.', $path, self::excerpt($value)));
        $types = $field['types'] ?? (isset($field['typeSet']) ? ($definition['blockTypeSets'][$field['typeSet']] ?? null) : null);
        if (! is_array($types)) {
            $this->assertValuesMatchFields($definition, $field['fields'] ?? [], $value, $path);

            return;
        }
        Assert::assertArrayHasKey('type', $value, sprintf('%s: a block has a type.', $path));
        $type = array_values(array_filter($types, fn (array $type): bool => $type['id'] === $value['type']));
        Assert::assertCount(1, $type, sprintf('%s: no block type %s in %s.', $path, json_encode($value['type']), $field['name']));
        $this->assertValuesMatchFields($definition, $type[0]['fields'] ?? [], $value, $path, ['type']);
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function assertMatchesInlineSchema(mixed $value, array $schema, string $message): void
    {
        $result = self::protocolValidator()->validate(json_decode((string) json_encode($value)), json_decode((string) json_encode($schema)));
        $errors = $result->error() !== null ? (new ErrorFormatter)->format($result->error()) : [];
        Assert::assertTrue($result->isValid(), trim($message."\n".json_encode($errors, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)));
    }

    private static function excerpt(mixed $value): string
    {
        return mb_substr((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 200);
    }
}
