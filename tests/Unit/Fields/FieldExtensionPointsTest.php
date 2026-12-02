<?php

namespace Panneau\Tests\Unit\Fields;

use Panneau\Fields\Field;
use Panneau\Fields\Password;
use Panneau\Fields\Slug;
use Panneau\Fields\Tel;
use Panneau\Fields\Text;
use Panneau\Forms\ValidationContext;
use Panneau\Tests\TestCase;
use ReflectionMethod;

/**
 * What a field type of a plugin or a site extends (#345): `typeDefinition()` rather than
 * `toDefinition()`, `readValue()` rather than the closure of `resolveUsing()`, and the setters
 * rather than the properties.
 */
class FieldExtensionPointsTest extends TestCase
{
    public function test_to_definition_is_final(): void
    {
        $this->assertTrue((new ReflectionMethod(Field::class, 'toDefinition'))->isFinal());
    }

    public function test_the_settings_of_the_type_go_under_those_of_settings(): void
    {
        $field = new class('rating') extends Text
        {
            protected function typeDefinition(): array
            {
                return ['scale' => 5, 'settings' => ['stars' => true, 'color' => 'gold']];
            }
        };

        $this->assertSame(
            ['name' => 'rating', 'type' => 'text', 'scale' => 5, 'settings' => ['stars' => true, 'color' => 'gold']],
            $field->toDefinition(),
        );
        $this->assertSame(
            ['stars' => true, 'color' => 'red', 'size' => 'small'],
            $field->settings(['color' => 'red', 'size' => 'small'])->toDefinition()['settings'],
        );
    }

    public function test_a_password_stays_secret_with_settings_of_its_own(): void
    {
        $definition = Password::make('password')->settings(['autocomplete' => 'new-password'])->min(10)->toDefinition();

        $this->assertSame(['secret' => true, 'autocomplete' => 'new-password'], $definition['settings']);
        // Its own min replaces the length of the default rules
        $this->assertSame([['rule' => 'required', 'mode' => 'create'], ['rule' => 'min', 'value' => 10]], $definition['rules']);
        $this->assertSame(['secret' => false], Password::make('password')->settings(['secret' => false])->toDefinition()['settings']);
    }

    public function test_a_phone_number_keeps_the_country_of_the_config_with_other_settings(): void
    {
        config(['panneau.phones.country' => 'FR']);

        $this->assertSame(['country' => 'FR', 'extension' => true], Tel::make('phone')->extension()->toDefinition()['settings']);
        $this->assertSame(['extension' => true, 'country' => 'CA'], Tel::make('phone')->extension()->country('CA')->toDefinition()['settings']);
    }

    public function test_a_phone_number_with_its_own_country_does_not_read_the_config(): void
    {
        config(['panneau.phones.country' => 'Canada']);

        $this->assertSame(['country' => 'CA'], Tel::make('phone')->country('CA')->toDefinition()['settings']);
        $this->expectException(\InvalidArgumentException::class);
        Tel::make('phone')->toDefinition();
    }

    public function test_read_value_gives_the_value_to_resolve_and_to_the_stored_references(): void
    {
        $field = new class('page') extends Text
        {
            protected function readValue(object $item): mixed
            {
                return $item->data['page'] ?? null;
            }

            public function stores(ValidationContext $context, string $path, string $id): bool
            {
                return $this->storesReference($context, $path, $id);
            }
        };
        $item = (object) ['page' => 'not this one', 'data' => ['page' => '12']];

        $this->assertSame('12', $field->resolve($item));
        $this->assertTrue($field->stores(new ValidationContext(item: $item), 'page', '12'));
        $this->assertFalse($field->stores(new ValidationContext(item: $item), 'page', '13'));
    }

    public function test_read_value_is_the_closure_of_resolve_using_or_the_property(): void
    {
        $item = (object) ['title' => 'Hello'];

        $this->assertSame('Hello', Text::make('title')->resolve($item));
        $this->assertSame('HELLO', Text::make('title')->resolveUsing(fn (object $item): string => strtoupper($item->title))->resolve($item));
    }

    public function test_not_unique_turns_unique_off_and_forgets_its_scope(): void
    {
        $slug = Slug::make('slug')->unique(fn (): null => null)->notUnique();

        $this->assertFalse($slug->isUnique());
        $this->assertNull($slug->uniqueScope());
        $this->assertFalse($slug->hasCheck());
        $this->assertSame(['name' => 'slug', 'type' => 'slug'], $slug->toDefinition());
    }
}
