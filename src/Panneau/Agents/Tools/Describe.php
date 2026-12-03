<?php

namespace Panneau\Agents\Tools;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Panneau\Agents\ResourceDescription;
use Panneau\Agents\ToolCall;
use Panneau\Contracts\Fields\NestsFields;
use Panneau\Definition\DefinitionBuilder;
use Panneau\Fields\Field;
use Panneau\Forms\FormMode;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `describe`: the resources the user can list, or one of them, from their definition. The fields
 * of a resource give the `example` of their value (`Field::example()`), which the definition of
 * the app doesn't carry: at every level, keyed by locale for a localized field.
 */
final class Describe extends BaseTool
{
    public function __construct(
        ValidatorFactory $validator,
        Config $config,
        private readonly DefinitionBuilder $definitions,
        private readonly ResourceRegistry $resources,
        private readonly ResourceDescription $description,
    ) {
        parent::__construct($validator, $config);
    }

    public function name(): string
    {
        return 'describe';
    }

    public function description(): string
    {
        return 'Describes the content you can work with. Without `resource`, lists the resources you can read. '
            .'With `resource`, describes it: its fields, the filters and sorts of its list, and its actions (`parts` picks some of them). '
            .'Call it before `find_items` to know which filters, sorts and fields a resource takes.';
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'resource' => ['type' => 'string', 'minLength' => 1, 'description' => 'The id of a resource. Without it, lists the resources.'],
                'parts' => [
                    'type' => 'array',
                    'items' => ['type' => 'string', 'enum' => ResourceDescription::PARTS],
                    'minItems' => 1,
                    'description' => 'With `resource`: the parts to describe. All of them by default.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    protected function rules(): array
    {
        return [
            'resource' => ['sometimes', 'string', 'min:1'],
            'parts' => ['sometimes', 'list', 'min:1'],
            'parts.*' => ['string', 'in:'.implode(',', ResourceDescription::PARTS)],
        ];
    }

    protected function conflicts(array $arguments): array
    {
        return isset($arguments['parts']) && ! isset($arguments['resource'])
            ? ['parts' => __('`parts` describes a resource: it needs a `resource`.')]
            : [];
    }

    protected function run(ToolCall $call, array $arguments): array
    {
        $definition = $this->definitions->build($call->user);
        if (! isset($arguments['resource'])) {
            $list = ['resources' => $this->description->resources($definition)];
            if (isset($definition['context'])) {
                $list['context'] = $definition['context'];
            }

            return $list;
        }

        $id = $arguments['resource'];
        $resource = $this->resources->find($id);
        $described = null;
        foreach (is_array($definition['resources'] ?? null) ? $definition['resources'] : [] as $candidate) {
            if (is_array($candidate) && ($candidate['id'] ?? null) === $id && ($candidate['abilities']['viewAny'] ?? false) === true) {
                $described = $candidate;
            }
        }
        if ($resource === null || $described === null) {
            throw new NotFoundHttpException(sprintf('No resource "%s".', $id));
        }

        $locales = is_array($definition['locales'] ?? null) ? array_values(array_filter($definition['locales'], is_string(...))) : [];
        $blockTypeSets = is_array($definition['blockTypeSets'] ?? null) ? $definition['blockTypeSets'] : [];

        return $this->description->resource(
            $this->withExamples($described, $resource, $locales, $blockTypeSets),
            $arguments['parts'] ?? ResourceDescription::PARTS,
            $this->resources->hasTrash($resource),
            $this->resources->duplicable($resource),
            $blockTypeSets,
        );
    }

    /**
     * The definition of a resource, with the `example` of each field that gives one, found by
     * name among the fields of the resource, of its types, and at every level: in the fields that
     * a field holds (`NestsFields`), and in the block types of repeaters, those of the definition's `blockTypeSets`
     * included, which get their examples there.
     *
     * @param  array<string, mixed>  $definition
     * @param  list<string>  $locales  The content locales of the definition.
     * @param  array<array-key, mixed>  $blockTypeSets
     * @return array<string, mixed>
     */
    private function withExamples(array $definition, Resource $resource, array $locales, array &$blockTypeSets): array
    {
        $definition['fields'] = self::examples($definition['fields'] ?? [], $resource->allFields(), $locales, $blockTypeSets);
        $types = [];
        foreach ($resource->resourceTypes() as $type) {
            $types[$type->id()] = $resource->fieldsOfType($type);
        }
        foreach (is_array($definition['types'] ?? null) ? $definition['types'] : [] as $index => $type) {
            if (is_array($type) && isset($types[$type['id'] ?? null])) {
                $definition['types'][$index]['fields'] = self::examples($type['fields'] ?? [], $types[$type['id']], $locales, $blockTypeSets);
            }
        }

        return $definition;
    }

    /**
     * @param  list<Field>  $fields
     * @param  list<string>  $locales
     * @param  array<array-key, mixed>  $blockTypeSets
     */
    private static function examples(mixed $definitions, array $fields, array $locales, array &$blockTypeSets): mixed
    {
        if (! is_array($definitions)) {
            return $definitions;
        }
        $byName = [];
        foreach ($fields as $field) {
            $byName[$field->name()] = $field;
        }
        foreach ($definitions as $index => $definition) {
            $field = is_array($definition) && is_string($definition['name'] ?? null) ? ($byName[$definition['name']] ?? null) : null;
            if ($field === null) {
                continue;
            }
            $example = self::example($field, $locales);
            if ($example !== null) {
                $definitions[$index]['example'] = $example;
            }
            if (! $field instanceof NestsFields) {
                continue;
            }
            // What the field holds, as its definition says it: `fields`, or one set per type
            $sets = [];
            foreach ($field->fieldSets() as $set) {
                $sets[$set->type ?? ''] = $set->fields;
            }
            if (isset($definition['fields'], $sets[''])) {
                $definitions[$index]['fields'] = self::examples($definition['fields'], $sets[''], $locales, $blockTypeSets);
            }
            if (is_array($definition['types'] ?? null)) {
                $definitions[$index]['types'] = self::blockTypeExamples($definition['types'], $sets, $locales, $blockTypeSets);
            }
            $set = $definition['typeSet'] ?? null;
            if ((is_string($set) || is_int($set)) && is_array($blockTypeSets[$set] ?? null)) {
                $blockTypeSets[$set] = self::blockTypeExamples($blockTypeSets[$set], $sets, $locales, $blockTypeSets);
            }
        }

        return $definitions;
    }

    /**
     * The block types of a field, with the examples of their fields.
     *
     * @param  array<array-key, mixed>  $types
     * @param  array<string, list<Field>>  $sets  The fields of each block type, by id.
     * @param  list<string>  $locales
     * @param  array<array-key, mixed>  $blockTypeSets
     * @return array<array-key, mixed>
     */
    private static function blockTypeExamples(array $types, array $sets, array $locales, array &$blockTypeSets): array
    {
        foreach ($types as $index => $type) {
            if (is_array($type) && is_string($type['id'] ?? null) && isset($type['fields'])) {
                $types[$index]['fields'] = self::examples($type['fields'], $sets[$type['id']] ?? [], $locales, $blockTypeSets);
            }
        }

        return $types;
    }

    /**
     * The example of a field: keyed by locale for a localized field, in the locales it requires,
     * or the first locale of the definition.
     *
     * @param  list<string>  $locales
     */
    private static function example(Field $field, array $locales): mixed
    {
        $example = $field->example();
        if ($example === null || ! $field->isLocalized() || $locales === []) {
            return $example;
        }
        $required = array_values(array_filter(
            $locales,
            fn (string $locale): bool => $field->isRequiredIn($locale, FormMode::Create) || $field->isRequiredIn($locale, FormMode::Update),
        ));

        return array_fill_keys($required !== [] ? $required : [$locales[0]], $example);
    }
}
