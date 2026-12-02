<?php

namespace App\Panneau\Resources;

use Panneau\Fields\Fields;
use Panneau\Fields\Text;
use Panneau\Fields\TextLocalized;
use Panneau\Support\Resource;
use Panneau\Support\ResourceType;

class Contacts extends Resource
{
    public function fields(): array
    {
        return [
            TextLocalized::make('title')->isRequired(null)->hideInForm(),
            TextLocalized::make('summary')->isRequired(['fr']),
            Text::make('email')->isRequired(true),
            TextLocalized::make('intro')->isRequired($this->locales()),
            Fields::make('contact')->withFields([
                Text::make('internal')->hideInForm(),
                Text::make('email')->isRequired(),
                TextLocalized::make('city')->isRequired(['fr']),
                ...array_map(fn (string $name) => Text::make($name)->hideInForm(), ['a', 'b']),
            ]),
            ...array_map(fn (string $locale) => Fields::make($locale)->withFields([
                Text::make('label')->isRequired(),
            ]), ['fr', 'en']),
        ];
    }

    private function locales(): array
    {
        return ['fr'];
    }
}

class QuoteBlock extends ResourceType
{
    public function fields(): array
    {
        return [
            Text::make('source')->hideInForm(),
        ];
    }
}

class LinkBlock extends ResourceType
{
    public function fields(): array
    {
        return array_merge(parent::fields(), [
            Text::make('url')->isRequired(),
        ]);
    }
}
?>
-----
<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Panneau\Fields\Group;
use Panneau\Fields\Text;
use Panneau\Support\ResourceType;

class Contacts extends Resource
{
    public function fields(): array
    {
        return [
            Text::make('title')->localized()->required()->notInForm(),
            Text::make('summary')->localized()->requiredLocales(['fr']),
            Text::make('email')->required(),
            // TODO(panneau-5): 'intro' was required with isRequired($this->locales()): requiredLocales($this->locales()) if it is a list of locales, to require only those
            Text::make('intro')->localized()->required(),
            Group::make('contact')->fields([
                // TODO(panneau-5): 'internal' was hidden from the form (hideInForm()): notInForm() only applies to the fields at the top of a resource, not in a group or a block
                Text::make('internal')->notInForm(),
                // TODO(panneau-5): 'email' was required in the form only (isRequired()): 1.x never validated the fields of a group or a block, 5.x does. Check that existing items have a value, or remove required()
                Text::make('email')->required(),
                // TODO(panneau-5): 'city' was required in the form only (isRequired()): 1.x never validated the fields of a group or a block, 5.x does. Check that existing items have a value, or remove requiredLocales()
                Text::make('city')->localized()->requiredLocales(['fr']),
                // TODO(panneau-5): The field was hidden from the form (hideInForm()): notInForm() only applies to the fields at the top of a resource, not in a group or a block
                ...array_map(fn (string $name) => Text::make($name)->notInForm(), ['a', 'b']),
            ]),
            ...array_map(fn (string $locale) => Group::make($locale)->fields([
                // TODO(panneau-5): 'label' was required in the form only (isRequired()): 1.x never validated the fields of a group or a block, 5.x does. Check that existing items have a value, or remove required()
                Text::make('label')->required(),
            ]), ['fr', 'en']),
        ];
    }

    private function locales(): array
    {
        return ['fr'];
    }
}

// TODO(panneau-5): a 1.x resource type: a BlockType of the Repeater of the blocks (BlockTypes::register() of laravel-folklore 2), then delete it
class QuoteBlock extends ResourceType
{
    public function fields(): array
    {
        return [
            // TODO(panneau-5): 'source' was hidden from the form (hideInForm()): notInForm() only applies to the fields at the top of a resource, not in a group or a block
            Text::make('source')->notInForm(),
        ];
    }
}

// TODO(panneau-5): a 1.x resource type: a BlockType of the Repeater of the blocks (BlockTypes::register() of laravel-folklore 2), then delete it
class LinkBlock extends ResourceType
{
    public function fields(): array
    {
        return array_merge(parent::fields(), [
            // TODO(panneau-5): 'url' was required in the form only (isRequired()): 1.x never validated the fields of a group or a block, 5.x does. Check that existing items have a value, or remove required()
            Text::make('url')->required(),
        ]);
    }
}
?>
