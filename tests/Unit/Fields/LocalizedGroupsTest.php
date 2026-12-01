<?php

namespace Panneau\Tests\Unit\Fields;

use Illuminate\Validation\ValidationException;
use Panneau\Fields\BlockType;
use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Media;
use Panneau\Fields\Repeater;
use Panneau\Fields\Text;
use Panneau\Forms\Form;
use Panneau\Forms\ValidationContext;
use Panneau\Tests\TestCase;

/**
 * A localized group or repeater has a value per locale, each serialized and validated as a
 * group or a list of blocks (#324).
 */
class LocalizedGroupsTest extends TestCase
{
    /**
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $fields, array $input): array
    {
        return Form::validate($this->app['validator'], $fields, $input, new ValidationContext(locales: ['fr', 'en']));
    }

    /**
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    private function errors(array $fields, array $input): array
    {
        try {
            $this->validate($fields, $input);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        return [];
    }

    public function test_a_localized_group_is_serialized_per_locale(): void
    {
        $video = Group::make('video')->localized()->fields([Media::make('media'), Text::make('embed')]);
        $stored = ['fr' => ['media' => ['id' => '12'], 'embed' => null], 'en' => null];

        $this->assertSame($stored, $video->serialize($stored));
        $this->assertSame(
            ['fr' => ['media' => ['id' => '12'], 'embed' => 'https://youtu.be/x'], 'en' => ['media' => null, 'embed' => null]],
            $video->serialize((object) ['fr' => (object) ['media' => '12', 'embed' => 'https://youtu.be/x', 'other' => 1], 'en' => []]),
        );
        // Not localized: as before
        $this->assertSame(['media' => ['id' => '12'], 'embed' => null], Group::make('video')->fields([Media::make('media'), Text::make('embed')])->serialize(['media' => '12']));
    }

    public function test_a_localized_repeater_is_serialized_per_locale(): void
    {
        $blocks = Repeater::make('blocks')->localized()->types([BlockType::make('quote', 'Quote', [Text::make('text')])]);

        $this->assertSame(
            ['fr' => [['type' => 'quote', 'text' => 'Bonjour']], 'en' => []],
            $blocks->serialize(['fr' => [['type' => 'quote', 'text' => 'Bonjour', 'other' => 1]], 'en' => []]),
        );
    }

    public function test_each_locale_of_a_localized_group_is_validated_as_a_group(): void
    {
        $fields = [Group::make('video')->localized()->fields([Text::make('title')->required()->max(5), Text::make('embed')])];

        $this->assertSame(
            ['video.fr.title', 'video.en.title'],
            array_keys($this->errors($fields, ['video' => ['fr' => ['embed' => 'x'], 'en' => ['title' => 'Too long']]])),
        );
        // A locale without a group is not checked
        $this->assertSame([], $this->errors($fields, ['video' => ['fr' => ['title' => 'Titre'], 'en' => null]]));
    }

    public function test_each_locale_of_a_localized_repeater_is_validated_as_a_list(): void
    {
        $fields = [Repeater::make('blocks')->localized()->types([BlockType::make('quote', 'Quote', [Text::make('text')->required()])])];

        $this->assertSame(
            ['blocks.fr.0.text', 'blocks.en.0.type'],
            array_keys($this->errors($fields, ['blocks' => ['fr' => [['type' => 'quote']], 'en' => [['text' => 'x']]]])),
        );
    }

    public function test_a_localized_group_keeps_its_value_when_saved_back(): void
    {
        $fields = [Group::make('video')->localized()->fields([Text::make('title'), Text::make('embed')])];
        $stored = ['fr' => ['title' => 'Titre', 'embed' => null], 'en' => null];
        $serialized = $fields[0]->serialize($stored);

        $this->assertSame(['video' => $stored], $this->validate($fields, ['video' => $serialized]));
    }
}
