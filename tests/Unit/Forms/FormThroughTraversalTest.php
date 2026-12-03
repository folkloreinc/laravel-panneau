<?php

namespace Panneau\Tests\Unit\Forms;

use Illuminate\Validation\ValidationException;
use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\BlockType;
use Panneau\Fields\Concerns\WalksFieldSets;
use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Repeater;
use Panneau\Fields\Text;
use Panneau\Fields\Traversal\FieldSet;
use Panneau\Forms\Form;
use Panneau\Forms\RuleSet;
use Panneau\Forms\SaveContext;
use Panneau\Forms\ValidationContext;
use Panneau\Tests\TestCase;
use ReflectionMethod;

/**
 * Rules, extraction and preparation run the traversal of nested fields (decision 0034, #341):
 * a field type only says what one value needs, and a container only says what it holds.
 */
class FormThroughTraversalTest extends TestCase
{
    /** @var list<string> */
    public static array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::$seen = [];
    }

    /**
     * A text that records the paths it is told about, with the locale of the context.
     */
    private static function recording(string $name): Text
    {
        return new class($name) extends Text
        {
            protected function collectNestedRules(RuleSet $rules, string $path, mixed $value, ValidationContext $context): void
            {
                FormThroughTraversalTest::$seen[] = 'rules '.$path.' '.($context->locale ?? '-');
            }

            protected function extractValue(mixed $value, ValidationContext $context): mixed
            {
                FormThroughTraversalTest::$seen[] = 'extract '.($context->locale ?? '-');

                return $value;
            }

            protected function prepareValue(mixed $value, string $path, SaveContext $context): mixed
            {
                FormThroughTraversalTest::$seen[] = 'prepare '.$path;

                return is_string($value) ? strtoupper($value) : $value;
            }

            public function prepareAbsent(string $path, SaveContext $context): void
            {
                FormThroughTraversalTest::$seen[] = 'absent '.$path;
            }
        };
    }

    private static function columns(Field ...$fields): Field
    {
        return new class('columns', $fields) extends Field implements NestsFields
        {
            use WalksFieldSets;

            /**
             * @param  list<Field>  $columns
             */
            public function __construct(string $name, private array $columns)
            {
                parent::__construct($name);
            }

            public function type(): string
            {
                return 'columns';
            }

            public function fieldSets(): array
            {
                return [new FieldSet($this->columns)];
            }

            protected function valueRules(ValidationContext $context): array
            {
                return ['array'];
            }
        };
    }

    /**
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $input
     * @return list<string>
     */
    private function failures(array $fields, array $input): array
    {
        try {
            Form::validate($this->app['validator'], $fields, $input, new ValidationContext(locales: ['fr', 'en']));
        } catch (ValidationException $exception) {
            return array_keys($exception->errors());
        }

        return [];
    }

    public function test_the_whole_value_methods_are_final(): void
    {
        foreach (['collectRules', 'extract', 'prepare'] as $method) {
            $this->assertTrue((new ReflectionMethod(Field::class, $method))->isFinal(), $method);
        }
    }

    public function test_a_field_gets_the_locale_of_its_value_at_every_level(): void
    {
        $fields = [
            self::recording('title')->localized(),
            Repeater::make('blocks')->localized()->types([BlockType::make('quote', 'Quote', [self::recording('caption')])]),
        ];
        $input = ['title' => ['fr' => 'a', 'en' => 'b'], 'blocks' => ['fr' => [['type' => 'quote', 'caption' => 'c']], 'en' => []]];
        $context = new ValidationContext(locales: ['fr', 'en']);

        Form::rules($fields, $input, $context);
        Form::extract($fields, $input, $context);

        $this->assertSame([
            'rules title.fr fr', 'rules title.en en', 'rules blocks.fr.0.caption fr',
            'extract fr', 'extract en', 'extract fr',
        ], self::$seen);
    }

    public function test_a_container_of_a_plugin_is_validated_extracted_and_prepared_from_what_it_holds(): void
    {
        $fields = [self::columns(Text::make('left')->required(), self::recording('right'))];

        $this->assertSame(['columns.left'], $this->failures($fields, ['columns' => ['right' => 'b']]));
        $this->assertSame([], $this->failures($fields, ['columns' => null]));

        $validated = Form::validate($this->app['validator'], $fields, ['columns' => ['left' => 'a', 'right' => 'b', 'undeclared' => 1]], new ValidationContext);
        $this->assertSame(['columns' => ['left' => 'a', 'right' => 'b']], $validated);

        self::$seen = [];
        $this->assertSame(['columns' => ['left' => 'a', 'right' => 'B']], Form::prepare($fields, $validated, new SaveContext));
        $this->assertSame(['prepare columns.right'], self::$seen);

        // Saved without a value for a field it holds, then without a value at all
        self::$seen = [];
        Form::prepare($fields, ['columns' => ['left' => 'a']], new SaveContext);
        Form::prepare($fields, ['columns' => null], new SaveContext);
        $this->assertSame(['absent columns.right', 'absent columns.right'], self::$seen);
    }

    public function test_a_subclass_of_a_container_handles_its_own_value_once_its_fields_are_done(): void
    {
        $group = new class('seo') extends Group
        {
            protected function extractValue(mixed $value, ValidationContext $context): mixed
            {
                return is_array($value) ? [...$value, 'extracted' => true] : $value;
            }

            protected function prepareValue(mixed $value, string $path, SaveContext $context): mixed
            {
                return is_array($value) ? [...$value, 'prepared' => $path] : $value;
            }
        };
        $group->fields([self::recording('title')]);

        $validated = Form::validate($this->app['validator'], [$group], ['seo' => ['title' => 'a', 'undeclared' => 1]], new ValidationContext);
        $this->assertSame(['seo' => ['title' => 'a', 'extracted' => true]], $validated);
        $this->assertSame(['seo' => ['title' => 'A', 'extracted' => true, 'prepared' => 'seo']], Form::prepare([$group], $validated, new SaveContext));
    }

    public function test_the_fields_of_a_localized_group_saved_without_locales_are_told_for_every_locale(): void
    {
        $fields = [
            Group::make('box')->localized()->fields([self::recording('leaf')]),
            Repeater::make('blocks')->localized()->fields([self::recording('leaf')]),
        ];

        Form::prepare($fields, ['box' => null, 'blocks' => null], new SaveContext);
        $this->assertSame(['absent box.*.leaf', 'absent blocks.*.*.leaf'], self::$seen);

        self::$seen = [];
        Form::prepare($fields, ['box' => ['fr' => null], 'blocks' => ['fr' => []]], new SaveContext);
        $this->assertSame(['absent box.fr.leaf', 'absent blocks.fr.*.leaf'], self::$seen);
    }

    public function test_a_field_that_is_not_stored_is_left_out_at_every_level(): void
    {
        $unstored = fn (): Field => new class('roles') extends Text
        {
            public function isStored(): bool
            {
                return false;
            }
        };
        $fields = [$unstored(), Group::make('box')->fields([$unstored(), Text::make('name')])];

        $this->assertSame(
            ['box' => ['name' => 'a']],
            Form::prepare($fields, ['roles' => 'x', 'box' => ['roles' => 'y', 'name' => 'a']], new SaveContext),
        );
    }

    public function test_one_value_of_a_field_can_be_extracted_and_prepared_alone(): void
    {
        $group = Group::make('seo')->localized()->fields([self::recording('title')]);
        $context = new ValidationContext(locales: ['fr', 'en']);

        $this->assertSame(['fr' => ['title' => 'a']], $group->extract(['fr' => ['title' => 'a', 'x' => 1], 'de' => ['title' => 'b']], $context));
        self::$seen = [];
        $this->assertSame(['fr' => ['title' => 'A']], $group->prepare(['fr' => ['title' => 'a']], 'page.seo', new SaveContext));
        $this->assertSame(['prepare page.seo.fr.title'], self::$seen);
    }
}
