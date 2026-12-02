<?php

namespace Panneau\Tests\Unit\Testing;

use Illuminate\Validation\ValidationException;
use Panneau\Fields\Password;
use Panneau\Fields\Text;
use Panneau\Forms\FormMode;
use Panneau\Testing\SubmitsFields;
use Panneau\Tests\TestCase;

class SubmitsFieldsTest extends TestCase
{
    public function test_values_are_validated_then_prepared(): void
    {
        $values = SubmitsFields::submit(
            [Text::make('title')->required(), Password::make('password')],
            ['title' => 'Hello', 'password' => 'correct horse battery', 'other' => 'dropped'],
        );

        $this->assertSame(['title', 'password'], array_keys($values));
        $this->assertSame('Hello', $values['title']);
        // Prepared for the repository: hashed
        $this->assertNotSame('correct horse battery', $values['password']);
    }

    public function test_invalid_values_throw(): void
    {
        $this->expectException(ValidationException::class);

        SubmitsFields::submit([Text::make('title')->required()], []);
    }

    public function test_an_update_can_be_partial_and_localized(): void
    {
        $fields = [Text::make('title')->required(), Text::make('summary')->localized()];
        $item = (object) ['title' => 'Hello'];

        $values = SubmitsFields::submit($fields, ['summary' => ['fr' => 'Bonjour', 'en' => 'Hello']], FormMode::Update, $item, ['fr', 'en'], partial: true);

        $this->assertSame(['summary' => ['fr' => 'Bonjour', 'en' => 'Hello']], $values);
    }

    public function test_the_locales_come_from_the_config(): void
    {
        config(['panneau.locales' => ['fr']]);

        $values = SubmitsFields::submit([Text::make('summary')->localized()], ['summary' => ['fr' => 'Bonjour', 'de' => 'Hallo']]);

        $this->assertSame(['summary' => ['fr' => 'Bonjour']], $values);
    }
}
