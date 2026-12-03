<?php

namespace Panneau\Tests\Unit\Fields;

use Illuminate\Validation\ValidationException;
use Panneau\Fields\Field;
use Panneau\Fields\Repeater;
use Panneau\Fields\Text;
use Panneau\Fields\Traversal\FieldSet;
use Panneau\Forms\Form;
use Panneau\Forms\SaveContext;
use Panneau\Forms\ValidationContext;
use Panneau\Tests\TestCase;

/**
 * A repeater says what its blocks hold with `fieldSets()` only (decision 0034, #341, #345): a
 * subclass that builds its block types there, late, never calling `types()`, has them in its
 * rules, its values and its JSON form.
 */
class RepeaterFieldSetsTest extends TestCase
{
    private static function blocks(): Repeater
    {
        return new class('blocks') extends Repeater
        {
            public int $built = 0;

            public function fieldSets(): array
            {
                $this->built++;

                return [
                    new FieldSet([Text::make('heading')->required()], list: true, type: 'heading'),
                    new FieldSet([Text::make('quote'), Repeater::make('sources')->fields([Text::make('name')])], list: true, type: 'quote'),
                ];
            }
        };
    }

    public function test_the_blocks_are_validated_with_the_fields_of_their_type(): void
    {
        try {
            Form::validate($this->app['validator'], [self::blocks()], ['blocks' => [['type' => 'heading'], ['type' => 'gone']]], new ValidationContext);
            $this->fail('The blocks are refused.');
        } catch (ValidationException $exception) {
            $this->assertSame(['blocks.0.heading', 'blocks.1.type'], array_keys($exception->errors()));
        }
    }

    public function test_the_blocks_are_extracted_prepared_and_serialized_with_the_fields_of_their_type(): void
    {
        $blocks = self::blocks();
        $input = ['blocks' => [
            ['type' => 'heading', 'heading' => 'A', 'quote' => 'undeclared'],
            ['type' => 'quote', 'quote' => 'B', 'sources' => [['name' => 'C', 'undeclared' => 1]]],
        ]];
        $expected = ['blocks' => [
            ['type' => 'heading', 'heading' => 'A'],
            ['type' => 'quote', 'quote' => 'B', 'sources' => [['name' => 'C']]],
        ]];

        $validated = Form::validate($this->app['validator'], [$blocks], $input, new ValidationContext);
        $this->assertSame($expected, $validated);
        $this->assertSame($expected, Form::prepare([$blocks], $validated, new SaveContext));
        $this->assertSame($expected['blocks'], $blocks->serialize($input['blocks']));
        $this->assertGreaterThan(0, $blocks->built);
    }

    public function test_the_types_of_a_repeater_are_its_own(): void
    {
        $this->assertTrue((new \ReflectionProperty(Repeater::class, 'types'))->isPrivate());
        $this->assertFalse(method_exists(Repeater::class, 'fieldsOfBlock'));
        $this->assertInstanceOf(Field::class, self::blocks());
    }
}
