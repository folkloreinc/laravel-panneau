<?php

namespace Panneau\Tests\Unit\Fields;

use Illuminate\Validation\ValidationException;
use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Link;
use Panneau\Fields\Text;
use Panneau\Forms\Form;
use Panneau\Forms\FormMode;
use Panneau\Forms\ValidationContext;
use Panneau\Tests\TestCase;

/**
 * A localized field required in some locales only (#325).
 */
class RequiredLocalesTest extends TestCase
{
    /**
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    private function errors(array $fields, array $input, FormMode $mode = FormMode::Create): array
    {
        try {
            Form::validate($this->app['validator'], $fields, $input, new ValidationContext(mode: $mode, locales: ['fr', 'en']));
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        return [];
    }

    public function test_the_definition_names_the_locales(): void
    {
        $this->assertSame(
            ['name' => 'title', 'type' => 'text', 'localized' => true, 'rules' => [['rule' => 'required', 'locales' => ['fr']]]],
            Text::make('title')->localized()->requiredLocales(['fr', 'fr'])->toDefinition(),
        );
        // Without locales, as before
        $this->assertSame([['rule' => 'required']], Text::make('title')->localized()->required()->toDefinition()['rules']);
    }

    public function test_only_the_required_locales_are_required(): void
    {
        $fields = [Text::make('title')->localized()->requiredLocales(['fr'])];

        $this->assertSame([], $this->errors($fields, ['title' => ['fr' => 'Titre', 'en' => null]]));
        $this->assertSame([], $this->errors($fields, ['title' => ['fr' => 'Titre']]));
        $this->assertSame(['title.fr'], array_keys($this->errors($fields, ['title' => ['fr' => '', 'en' => 'Title']])));
        $this->assertSame(['title', 'title.fr'], array_keys($this->errors($fields, [])));
        // Every locale without locales
        $this->assertSame(['title.en'], array_keys($this->errors([Text::make('title')->localized()->required()], ['title' => ['fr' => 'Titre']])));
    }

    public function test_a_field_required_in_no_locale_of_the_form_is_optional(): void
    {
        $fields = [Text::make('title')->localized()->requiredLocales(['de'])];

        $this->assertSame([], $this->errors($fields, []));
    }

    public function test_the_locales_and_the_mode_combine(): void
    {
        $title = Text::make('title')->localized()->requiredLocales(['fr'], mode: FormMode::Create);

        $this->assertTrue($title->isRequiredIn('fr', FormMode::Create));
        $this->assertFalse($title->isRequiredIn('en', FormMode::Create));
        $this->assertFalse($title->isRequiredIn('fr', FormMode::Update));
        $this->assertFalse($title->isRequiredIn('fr'));
        $this->assertTrue(Text::make('title')->localized()->requiredLocales(['fr'])->isRequiredIn('fr'));
        $this->assertSame([], $this->errors([$title], ['title' => ['en' => 'Title']], FormMode::Update));
    }

    public function test_fields_validated_per_locale_require_some_locales_only(): void
    {
        $this->assertSame(
            ['video.fr'],
            array_keys($this->errors([Group::make('video')->localized()->requiredLocales(['fr'])->fields([Text::make('embed')])], ['video' => ['en' => ['embed' => 'x']]])),
        );
        $this->assertSame(
            [],
            $this->errors([Link::make('cta')->localized()->requiredLocales(['fr'])], ['cta' => ['fr' => ['type' => 'url', 'url' => 'https://example.com']]]),
        );
    }

    public function test_a_field_that_is_not_localized_ignores_the_locales(): void
    {
        $this->assertSame(['title'], array_keys($this->errors([Text::make('title')->requiredLocales(['fr'])], [])));
    }
}
