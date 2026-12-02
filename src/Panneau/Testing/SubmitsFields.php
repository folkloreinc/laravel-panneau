<?php

namespace Panneau\Testing;

use Illuminate\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Validation\ValidationException;
use Panneau\Fields\Field;
use Panneau\Forms\Form;
use Panneau\Forms\FormMode;
use Panneau\Forms\SaveContext;
use Panneau\Forms\ValidationContext;

/**
 * Submits values to fields as an operation saves an item: validated, then prepared for the
 * repository. For the tests of a field type, of a plugin or of a site, which can't build the
 * contexts of the operations (their constructors are internal).
 *
 * ```php
 * $values = SubmitsFields::submit([Text::make('title')->required()], ['title' => 'Hello']);
 * ```
 *
 * It runs outside a request and a panel: the checks that need them pass (whether a related item
 * or a media exists and is viewable, uploads, unique slugs).
 */
final class SubmitsFields
{
    /**
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>  $input  The values sent, as the API receives them.
     * @param  object|null  $item  The item being updated.
     * @param  list<string>|null  $locales  The locales of localized fields. Null: `panneau.locales`,
     *                                      or the app's locale.
     * @param  bool  $partial  Only the fields present in the values are validated (`PATCH`).
     * @return array<string, mixed> The prepared values, as the repository gets them.
     *
     * @throws ValidationException
     */
    public static function submit(
        array $fields,
        array $input,
        FormMode $mode = FormMode::Create,
        ?object $item = null,
        ?array $locales = null,
        bool $partial = false,
    ): array {
        $container = Container::getInstance();
        $validated = Form::validate(
            $container->make(ValidationFactory::class),
            $fields,
            $input,
            new ValidationContext($mode, $locales ?? self::locales($container), $partial, $item),
        );

        return Form::prepare($fields, $validated, new SaveContext($mode, $item));
    }

    /**
     * @return list<string>
     */
    private static function locales(Container $container): array
    {
        $config = $container->make('config');
        $locales = $config->get('panneau.locales');
        if (is_array($locales) && $locales !== []) {
            return array_values(array_map(strval(...), $locales));
        }

        return [(string) $config->get('app.locale', 'en')];
    }
}
