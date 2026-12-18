<?php

namespace Panneau\Fields;

use ArrayObject;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use Panneau\Contracts\Fields\ReferencesItems;
use Panneau\Contracts\MediaValueReader;
use Panneau\Contracts\Resources\References;
use Panneau\Fields\Concerns\AcceptsFiles;
use Panneau\Forms\RuleSet;
use Panneau\Forms\ValidationContext;
use Panneau\Media\DefaultMediaValueReader;
use Panneau\Media\MediaTransform;
use Panneau\Resources\ResourceRegistry;

/**
 * Media of libraries: resources of kind `media` (`MediaResource`). One media, or a list with
 * `multiple()`.
 *
 * - **The libraries** are named by `resource()`, by class or id: one, or several in the order
 *   the picker shows them. Without, the field allows every library of the definition.
 * - **Requests** send an id, or `{ "id", "resource", "transform" }` with the media's library and
 *   the edits of the image for this use (the protocol's `MediaTransform`). Ids are unique only
 *   within their library, so a field that allows several libraries needs the `resource` of each
 *   media, among its libraries. An id is found through its library's repository, within its
 *   scope (`scope()` and its media types): an unknown id, or one outside the scope, is a `422`.
 *   `accept()` and `maxSize()` are checked on the MIME type and size of the media found, never
 *   on what the client sends.
 * - **The repository receives** `{ "id": "…" }`, with the `resource` of the media when the field
 *   allows several libraries, and a `transform` when the value has one: a list of them with
 *   `multiple()`. With Eloquent, the attribute needs a JSON column with the `array` cast. With
 *   `transforms(false)`, it receives the ids only (a string, or a list of them), for a column
 *   of ids, and transforms are ignored: the field then allows one library only.
 * - **Without transforms by default** (`panneau.media.transforms` false, for a site whose public
 *   pages don't render the edits of an image): a field without `transforms()` keeps no
 *   transform and has no editor, but keeps the shape of its values (`{ "id", "resource" }`), so
 *   it still allows several libraries. Its `crop()` rule and the `ratios()` of an `image` field
 *   are ignored: left out of the definition and never checked.
 * - **The `crop` rule** (`crop()`) checks the transform of each media: a crop for this use
 *   when it is `required`, and one of its `ratios` once rendered (a quarter turn swaps the width
 *   and the height of the crop), within one pixel.
 * - **Items** give the protocol's `MediaReference`: `{ "id", "resource", "label", "media",
 *   "transform" }`, where `resource` is the media's library, `label` its `itemTitle` and `media`
 *   its `MediaInfo`, at every level: in groups and blocks too. A media given as an item of its
 *   library (a model) is referenced by the id its library finds it with, and one given with its
 *   transform for this use (`{ "id": <item>, "transform" }`) keeps it when the field keeps
 *   transforms. Objects of the app are read by the `MediaValueReader` of the container.
 */
class Media extends Field implements ReferencesItems
{
    use AcceptsFiles {
        typeDefinition as filesTypeDefinition;
    }

    /**
     * @var list<string>
     *
     * @internal
     */
    protected array $resources = [];

    /**
     * Whether values keep their transform, as set with `transforms()`. Null: the default of the
     * config (`panneau.media.transforms`).
     *
     * @internal
     */
    protected ?bool $transforms = null;

    public function type(): string
    {
        return 'media';
    }

    /**
     * The libraries the field allows: classes or ids of `MediaResource`s, one, a list
     * (`resource([Images::class, Documents::class])`) or several arguments, in the order the
     * picker shows them. Without, the field allows every library of the definition.
     *
     * @param  string|array<array-key, string>  $resource
     */
    public function resource(string|array $resource, string ...$more): static
    {
        $resources = [...(is_string($resource) ? [$resource] : array_values($resource)), ...array_values($more)];
        $this->resources = array_values(array_unique($resources));
        $this->checkLibraries(count($this->resources));

        return $this;
    }

    /**
     * The libraries the field names, as given to `resource()`. Empty: every library of the
     * definition.
     *
     * @return list<string>
     */
    public function libraries(): array
    {
        return $this->resources;
    }

    /**
     * The library, when the field names one only.
     */
    public function relatedResource(): ?string
    {
        return count($this->resources) === 1 ? $this->resources[0] : null;
    }

    /**
     * Whether values keep the edits of the image for this use (`transform`). Without, the
     * repository receives ids only, so the field allows one library only, and the definition
     * says `"transforms": false`, so that clients send no transform and an `image` field has no
     * editor (panneau-js decision 0087). Without `transforms()`, the field follows
     * `panneau.media.transforms`, true by default.
     */
    public function transforms(bool $transforms = true): static
    {
        $this->transforms = $transforms;
        $this->checkLibraries(count($this->resources));
        $this->checkCrop();

        return $this;
    }

    /**
     * The `crop` rule: each media of a value needs a crop for this use (`required`), and a crop
     * must have one of the `ratios` (`16:9`, `1:1`) once rendered. A crop has a ratio when its
     * height is within one pixel of its width divided by the ratio.
     *
     * @param  array<array-key, string>  $ratios
     */
    public function crop(array $ratios = [], bool $required = false, ?string $message = null): static
    {
        $value = [];
        if (count($ratios) > 0) {
            $value['ratios'] = self::ratioList($ratios);
        }
        $value['required'] = $required;
        $this->rule('crop', $value, $message);
        $this->checkCrop();

        return $this;
    }

    /**
     * Whether values keep the edits of the image for this use: as set with `transforms()`, or
     * else as `panneau.media.transforms` says (true by default).
     */
    public function keepsTransforms(): bool
    {
        return $this->transforms ?? self::transformsByDefault();
    }

    /**
     * Whether the field drops transforms because of `panneau.media.transforms`, not because of
     * its own `transforms(false)`: its `crop()` rule and its `ratios()` are then ignored, and its
     * values keep their shape (`{ "id", "resource" }`).
     *
     * @internal
     */
    protected function dropsTransformsByDefault(): bool
    {
        return $this->transforms === null && ! self::transformsByDefault();
    }

    /**
     * Whether values are objects that can keep the library of each media: all but those of a
     * field with `transforms(false)`, which keeps ids only.
     */
    private function keepsEntries(): bool
    {
        return $this->transforms !== false;
    }

    /**
     * `panneau.media.transforms`: whether the fields without `transforms()` keep transforms. True
     * without the config, as when fields are built without an app (definitions in tests, exports).
     */
    private static function transformsByDefault(): bool
    {
        $container = Container::getInstance();

        return ! $container->bound('config') || $container->make('config')->get('panneau.media.transforms', true) !== false;
    }

    protected function typeDefinition(): array
    {
        $definition = $this->filesTypeDefinition();
        if (count($this->resources) > 0) {
            $definition['resource'] = count($this->resources) === 1 ? $this->resources[0] : $this->resources;
        }
        if (! $this->keepsTransforms()) {
            $definition['transforms'] = false;
        }
        // The crop rule of a field without transforms by default is ignored, so not sent
        if ($this->dropsTransformsByDefault() && $this->hasRule('crop')) {
            $definition['rules'] = array_values(array_filter($this->portableRules, fn (array $rule): bool => $rule['rule'] !== 'crop'));
        }

        return $definition;
    }

    /**
     * An id, or a list of them: with the library of the media when the field allows several.
     */
    public function example(): mixed
    {
        $entry = '1';
        if ($this->keepsEntries() && count($this->resources) > 1) {
            $entry = ['id' => '1', 'resource' => Container::getInstance()->make(ResourceRegistry::class)->idOf($this->resources[0])];
        }

        return $this->multiple ? [$entry] : $entry;
    }

    protected function valueRules(ValidationContext $context): array
    {
        return $this->multiple ? ['array', 'list'] : [];
    }

    protected function collectNestedRules(RuleSet $rules, string $path, mixed $value, ValidationContext $context): void
    {
        $libraries = $this->allowedLibraries($context);
        $entryRules = [$this->mediaRule($context, $libraries), ...$this->foundMediaRules($context, $libraries), ...$this->cropRules()];
        if ($this->multiple) {
            $rules->attribute($path.'.*', $this->label ?? str_replace('_', ' ', $this->name));
            $rules->add($path.'.*', ['required', ...$entryRules]);
        } else {
            $rules->add($path, $entryRules);
        }
    }

    /**
     * `accept` and `maxSize` are checked on each media found, and `crop` on the transform of each
     * media, by `collectNestedRules()`.
     */
    protected function toLaravelRule(array $rule, string $prefix): ?array
    {
        return in_array($rule['rule'], ['accept', 'maxSize', 'crop'], true) ? null : parent::toLaravelRule($rule, $prefix);
    }

    /**
     * Checks a list of ratios (`16:9`).
     *
     * @param  array<array-key, mixed>  $ratios
     * @return list<string>
     *
     * @internal
     */
    protected static function ratioList(array $ratios): array
    {
        $list = [];
        foreach ($ratios as $ratio) {
            if (! is_string($ratio) || MediaTransform::parseRatio($ratio) === null) {
                throw new InvalidArgumentException(sprintf('"%s" is not a ratio: write it width:height, such as 16:9.', is_scalar($ratio) ? $ratio : get_debug_type($ratio)));
            }
            $list[] = $ratio;
        }

        return array_values(array_unique($list));
    }

    protected function extractValue(mixed $value, ValidationContext $context): mixed
    {
        if ($value === null) {
            return null;
        }
        $keepsLibrary = count($this->allowedLibraries($context)) > 1;
        if ($this->multiple) {
            return is_array($value) ? array_values(array_map(fn (mixed $entry): array|string|null => $this->extractEntry($entry, $keepsLibrary), $value)) : [];
        }

        return $this->extractEntry($value, $keepsLibrary);
    }

    /**
     * Turns a value read from an item into references (`{ "id", "resource", "transform" }`), or a
     * list of them. The value is what the repository received, ids, or media items (objects, such as the
     * models of a relation), which the serializer turns into references.
     */
    protected function serializeValue(mixed $value): mixed
    {
        if (is_string($value) && in_array(substr(ltrim($value), 0, 1), ['[', '{'], true)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : $value;
        }
        if ($value instanceof Collection) {
            $value = $value->values()->all();
        } elseif ($value instanceof ArrayObject) {
            $value = $value->getArrayCopy();
        }
        if (! $this->multiple) {
            return $this->serializeEntry($value);
        }
        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }

        return array_values(array_filter(array_map($this->serializeEntry(...), $value), fn (mixed $entry): bool => $entry !== null));
    }

    public function queueReferences(mixed $value, References $references): void
    {
        $references->queueMedia($this, $value);
    }

    /**
     * One value as references to media, found in their library within its scope.
     */
    public function withReferences(mixed $value, References $references): mixed
    {
        if ($value === null || $value === '' || $value === []) {
            return $value;
        }

        return $references->mediaReferences($this, $value);
    }

    /**
     * The id of a value: an id, or an object with an `id`.
     *
     * @internal
     */
    public static function idOf(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? null;
        }
        if (is_int($value) || is_string($value) && $value !== '') {
            return (string) $value;
        }

        return null;
    }

    /**
     * @param  bool  $keepsLibrary  Whether the field allows several libraries, so that the value
     *                              keeps the library of the media.
     * @return array{id: string, resource?: string, transform?: array<string, mixed>}|string|null
     */
    private function extractEntry(mixed $value, bool $keepsLibrary): array|string|null
    {
        $id = self::idOf($value);
        if ($id === null || ! $this->keepsEntries()) {
            return $id;
        }
        $entry = ['id' => $id];
        if ($keepsLibrary && is_array($value) && is_string($value['resource'] ?? null)) {
            $entry['resource'] = $value['resource'];
        }
        $transform = $this->keepsTransforms() && is_array($value) ? MediaTransform::normalize($value['transform'] ?? null) : null;
        if ($transform !== null) {
            $entry['transform'] = $transform;
        }

        return $entry;
    }

    private function serializeEntry(mixed $value): mixed
    {
        $value = $this->readMedia($value);
        if (is_object($value)) {
            return $value;
        }
        $item = is_array($value) && is_object($value['id'] ?? null) ? $value['id'] : null;
        $id = $item === null ? self::idOf($value) : null;
        if ($item === null && $id === null) {
            return null;
        }
        $reference = ['id' => $item ?? $id];
        if ($this->keepsEntries() && is_array($value) && is_string($value['resource'] ?? null) && $value['resource'] !== '') {
            $reference['resource'] = $value['resource'];
        }
        $transform = $this->keepsTransforms() && is_array($value) ? MediaTransform::normalize($value['transform'] ?? null) : null;
        if ($transform !== null) {
            $reference['transform'] = $transform;
        }

        // A media item without a transform or a library is referenced as it is
        return $item !== null && count($reference) === 1 ? $item : $reference;
    }

    /**
     * One media of a value read from an item, through the `MediaValueReader`: the media item, or
     * `{ "id", "resource", "transform" }` whose `id` is the item or its id, as the reader gives
     * them (the transform isn't normalized yet). Null for a media that is gone. A value the
     * reader doesn't read, an id or a stored reference, is kept as it is.
     *
     * @internal Used by the field and by `MediaReferences`.
     */
    public function readMedia(mixed $value): mixed
    {
        $container = Container::getInstance();
        $reader = $container->bound(MediaValueReader::class) ? $container->make(MediaValueReader::class) : new DefaultMediaValueReader;
        $read = $reader->read($value);
        if ($read === null) {
            return $value instanceof ArrayObject ? $value->getArrayCopy() : $value;
        }
        if ($read->media === null) {
            return null;
        }
        if (is_object($read->media) && $read->transform === null && $read->resource === null) {
            return $read->media;
        }

        return array_filter(
            ['id' => is_int($read->media) ? (string) $read->media : $read->media, 'resource' => $read->resource, 'transform' => $read->transform],
            fn (mixed $entry): bool => $entry !== null,
        );
    }

    /**
     * A stored value is read as the item gives it, through the `MediaValueReader`: an object of
     * the app references the media it holds, never its own `id`.
     *
     * @internal
     */
    protected function readStoredReference(mixed $value): mixed
    {
        return $this->readMedia($value);
    }

    /**
     * Checks that a value is an id, or an object with an `id`, the `resource` of the media among
     * the field's libraries (required when it allows several), and an optional `transform`, of a
     * media of that library, within its scope.
     *
     * @param  list<string>  $libraries  From `allowedLibraries()`.
     * @return Closure(string, mixed, Closure): void
     */
    private function mediaRule(ValidationContext $context, array $libraries): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($context, $libraries): void {
            $id = self::idOf($value);
            if ($id === null) {
                $fail(__('The :attribute must be a media.'));

                return;
            }
            $library = self::libraryOf($value, $libraries);
            if ($library === false) {
                $fail(is_array($value) && array_key_exists('resource', $value) && $value['resource'] !== null
                    ? __('The library of the :attribute is not one this field allows.')
                    : __('The :attribute allows several libraries: name the library.'));

                return;
            }
            if ($this->keepsTransforms() && is_array($value) && ($error = MediaTransform::error($value['transform'] ?? null)) !== null) {
                $fail(__('The transform of the :attribute is invalid: :error.', ['error' => $error]));

                return;
            }
            $stored = fn (): bool => $this->storesReference($context, $attribute, $id, $library);
            if ($context->media !== null && ($context->media)($library, $id, $stored) === null) {
                $fail(__('The selected :attribute is invalid.'));
            }
        };
    }

    /**
     * The `crop` rules, checked on the transform of each media. A value that isn't a media, or
     * whose transform is invalid, is reported by the media rule.
     *
     * @return list<Closure(string, mixed, Closure): void>
     */
    private function cropRules(): array
    {
        // A field without transforms keeps no crop to check: its crop rule is ignored
        if (! $this->keepsTransforms()) {
            return [];
        }
        $checks = [];
        foreach ($this->portableRules as $rule) {
            $value = $rule['value'] ?? null;
            if ($rule['rule'] !== 'crop' || ! is_array($value)) {
                continue;
            }
            $ratios = is_array($value['ratios'] ?? null) ? array_values(array_filter($value['ratios'], is_string(...))) : [];
            $required = ($value['required'] ?? false) === true;
            $message = isset($rule['message']) && is_string($rule['message']) ? $rule['message'] : null;
            $checks[] = function (string $attribute, mixed $entry, Closure $fail) use ($ratios, $required, $message): void {
                $transform = is_array($entry) ? ($entry['transform'] ?? null) : null;
                if (self::idOf($entry) === null || MediaTransform::error($transform) !== null) {
                    return;
                }
                $size = MediaTransform::renderedCropSize($transform);
                if ($size === null) {
                    if ($required) {
                        $fail($message ?? __('The :attribute needs a crop.'));
                    }

                    return;
                }
                foreach ($ratios as $ratio) {
                    if (MediaTransform::matchesRatio($size['width'], $size['height'], $ratio)) {
                        return;
                    }
                }
                if (count($ratios) > 0) {
                    $fail($message ?? __('The crop of the :attribute must have one of these ratios: :ratios.', ['ratios' => implode(', ', $ratios)]));
                }
            };
        }

        return $checks;
    }

    /**
     * The ids of the libraries the field allows for a request: those it names, or every library
     * of the definition (`ValidationContext::$libraries`). Without a registry to ask, those it
     * names.
     *
     * @return list<string>
     */
    private function allowedLibraries(ValidationContext $context): array
    {
        $libraries = $context->libraries !== null ? ($context->libraries)($this->resources) : $this->resources;
        $this->checkLibraries(count($libraries));

        return $libraries;
    }

    /**
     * The library of a value: the `resource` it names, among the libraries, or the only library.
     * Null for the only library of the registry, when the field doesn't know its libraries.
     * False when the value names a library the field doesn't allow, or none when it allows
     * several.
     *
     * @param  list<string>  $libraries
     */
    private static function libraryOf(mixed $value, array $libraries): string|false|null
    {
        $named = is_array($value) ? ($value['resource'] ?? null) : null;
        if ($named !== null) {
            return is_string($named) && (count($libraries) === 0 || in_array($named, $libraries, true)) ? $named : false;
        }

        return count($libraries) > 1 ? false : ($libraries[0] ?? null);
    }

    /**
     * A field that keeps ids only (`transforms(false)`) keeps no crop, so it can't have the
     * `crop` rule. Without transforms by default (`panneau.media.transforms`), the rule is
     * ignored instead.
     */
    private function checkCrop(): void
    {
        if ($this->transforms === false && $this->hasRule('crop')) {
            throw new LogicException(sprintf(
                'The media field "%s" keeps ids only (transforms(false)), so it keeps no crop for the crop rule.',
                $this->name,
            ));
        }
    }

    /**
     * A field that keeps ids only (`transforms(false)`) can't keep the library of each media, so
     * it allows one library only.
     */
    private function checkLibraries(int $count): void
    {
        if ($this->transforms === false && $count > 1) {
            throw new LogicException(sprintf(
                'The media field "%s" keeps ids only (transforms(false)), so it allows one library only: name it with resource().',
                $this->name,
            ));
        }
    }

    /**
     * The `accept` and `maxSize` rules, checked on the MIME type and size of the media found. A
     * media that isn't found is reported by the media rule.
     *
     * @param  list<string>  $libraries  From `allowedLibraries()`.
     * @return list<Closure(string, mixed, Closure): void>
     */
    private function foundMediaRules(ValidationContext $context, array $libraries): array
    {
        $found = function (string $attribute, mixed $value) use ($context, $libraries): ?array {
            $id = self::idOf($value);
            $library = self::libraryOf($value, $libraries);
            if ($id === null || $library === false || $context->media === null) {
                return null;
            }

            return ($context->media)($library, $id, fn (): bool => $this->storesReference($context, $attribute, $id, $library));
        };
        $checks = [];
        foreach ($this->portableRules as $rule) {
            $value = $rule['value'] ?? null;
            $message = isset($rule['message']) && is_string($rule['message']) ? $rule['message'] : null;
            if ($rule['rule'] === 'accept' && is_array($value)) {
                $types = array_values(array_filter($value, is_string(...)));
                $checks[] = function (string $attribute, mixed $entry, Closure $fail) use ($found, $types, $message): void {
                    $media = $found($attribute, $entry);
                    $mime = $media['mime'] ?? null;
                    if ($media !== null && (! is_string($mime) || ! self::matchesMime($mime, $types))) {
                        $fail($message ?? __('The :attribute must be a file of type: :types.', ['types' => implode(', ', $types)]));
                    }
                };
            }
            if ($rule['rule'] === 'maxSize' && is_int($value)) {
                $checks[] = function (string $attribute, mixed $entry, Closure $fail) use ($found, $value, $message): void {
                    $media = $found($attribute, $entry);
                    $size = $media['size'] ?? null;
                    if ($media !== null && (! is_int($size) || $size > $value)) {
                        $fail($message ?? __('The :attribute must not be larger than :size bytes.', ['size' => $value]));
                    }
                };
            }
        }

        return $checks;
    }
}
