<?php

namespace App\Panneau\Resources;

use Folklore\Panneau\Fields\Blocks;
use Folklore\Panneau\Fields\PageSlugLocalized;
use Panneau\Fields\Audio;
use Panneau\Fields\Documents;
use Panneau\Fields\Fields;
use Panneau\Fields\Image;
use Panneau\Fields\ImageUpload;
use Panneau\Fields\Images;
use Panneau\Fields\Item;
use Panneau\Fields\MediaLocalized;
use Panneau\Fields\Password;
use Panneau\Fields\Radios;
use Panneau\Fields\ResourceItem;
use Panneau\Fields\ResourceItems;
use Panneau\Fields\Select;
use Panneau\Fields\Telephone;
use Panneau\Fields\Text;
use Panneau\Fields\TextLocalized;
use Panneau\Fields\Upload;
use Panneau\Fields\VideoLocalized;
use Panneau\Support\Resource;

class Venues extends Resource
{
    public function fields(): array
    {
        return [
            Upload::make('file')->withButton(),
            ImageUpload::make('cover')->withTransLabel('fields.cover')->uploadOnly(),
            Images::make('gallery'),
            VideoLocalized::make('trailer'),
            Audio::make('podcast'),
            Documents::make('press'),
            MediaLocalized::make('poster'),
            new Item('owner'),
            ResourceItem::make('city')->withResource('cities'),
            ResourceItems::make('events'),
            Fields::make('address')->withFields([
                Text::make('street')->withTransLabel('fields.street'),
                TextLocalized::make('city')->isRequired(['fr']),
            ]),
            Select::make('status')->withOptions(['open' => 'Open', 'closed' => 'Closed'])->withDefaultValue('open')->withoutReset(),
            Radios::make('size')->withOptions(['s', 'm', 'l']),
            Telephone::make('phone')->onlyForTypes(['venue']),
            Password::make('code'),
            Text::make('notes')->withAttributes(['rows' => 4])->isNullable(),
            PageSlugLocalized::make('slug')->isDisabled(),
            Blocks::make('blocks')->withoutType(\App\Panneau\Resources\Blocks\StackBlock::class)->onlyTypes(['text']),
            Image::make('logo'),
        ];
    }

    public function extraField()
    {
        $field = TextLocalized::make('tagline');

        return $field;
    }
}

?>
-----
<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Panneau\Fields\Media;
use Panneau\Fields\Relation;
use Panneau\Fields\Group;
use Panneau\Fields\Tel;
use Folklore\Panneau\Fields\PageSlug;
use Folklore\Panneau\Fields\Blocks;
use Panneau\Fields\Image;
use Panneau\Fields\Password;
use Panneau\Fields\Select;
use Panneau\Fields\Text;

class Venues extends Resource
{
    public function fields(): array
    {
        return [
            Media::make('file'),
            Image::make('cover')->label(__('fields.cover')),
            Image::make('gallery')->multiple(),
            Media::make('trailer')->accept(['video/*'])->localized(),
            Media::make('podcast')->accept(['audio/*']),
            // TODO(panneau-5): 'press' is documents: name a library of documents with resource(), or accept()
            Media::make('press')->multiple(),
            Media::make('poster')->localized(),
            // TODO(panneau-5): 'owner' is a relation: name the related resource with resource()
            Relation::make('owner'),
            Relation::make('city')->resource('cities'),
            Relation::make('events')->multiple(),
            Group::make('address')->fields([
                Text::make('street')->label(__('fields.street')),
                // TODO(panneau-5): 'city' was required in the form only (isRequired()): 1.x never validated the fields of a group or a block, 5.x does. Check that existing items have a value, or remove requiredLocales()
                Text::make('city')->localized()->requiredLocales(['fr']),
            ]),
            Select::make('status')->options(['open' => 'Open', 'closed' => 'Closed'])->default('open'),
            Select::make('size')->options(['s', 'm', 'l']),
            // TODO(panneau-5): 'phone' is a Tel: its values are in E.164 (+15145550199). List its column in panneau.phones.columns and run panneau:convert-phones (--dry-run -v first), or its forms refuse the numbers kept as typed
            Tel::make('phone')->onlyForTypes(['venue']),
            // TODO(panneau-5): 'code' is a Password: write-only and required to create only in 5.x. hashed(false) leaves the hashing to the repository, as in 1.x: remove it if neither the repository nor the model hashes. Not a password? Use Text
            Password::make('code')->hashed(false),
            // TODO(panneau-5): 'notes' had attributes for the JS (withAttributes()): settings(), or a JS plugin
            Text::make('notes'),
            // TODO(panneau-5): 'slug' couldn't be edited in 1.x (isDisabled()): keep readOnly() if the model generates the slug. Remove it to let the admin generate it from the title, or use disabledWhen() for some items only, such as the home page
            PageSlug::make('slug')->localized()->readOnly(),
            // TODO(panneau-5): 'blocks' left out a type (withoutType()): exceptTypes('id'), by id
            Blocks::make('blocks')->onlyTypes(['text']),
            Image::make('logo'),
        ];
    }

    public function extraField()
    {
        $field = Text::make('tagline')->localized();

        return $field;
    }
}

?>
