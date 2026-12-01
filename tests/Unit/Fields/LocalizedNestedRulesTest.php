<?php

namespace Panneau\Tests\Unit\Fields;

use Illuminate\Validation\ValidationException;
use Panneau\Fields\Embed;
use Panneau\Fields\Field;
use Panneau\Fields\Link;
use Panneau\Fields\Relation;
use Panneau\Fields\Url;
use Panneau\Forms\Form;
use Panneau\Forms\RuleSet;
use Panneau\Forms\ValidationContext;
use Panneau\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A localized field checks the value of each locale with every rule the field checks on a value
 * that isn't localized, the rules of its parts included, whatever its type.
 */
class LocalizedNestedRulesTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, list<string>>
     */
    private function errors(Field $field, array $input): array
    {
        $context = new ValidationContext(
            locales: ['fr', 'en'],
            relationExists: fn (string $resource, string $id): bool => in_array($id, ['1', '2'], true),
        );
        try {
            Form::validate($this->app['validator'], [$field], $input, $context);
        } catch (ValidationException $exception) {
            return $exception->errors();
        }

        return [];
    }

    /**
     * Each case: a field, a valid value, an invalid value and the key of its error, for one
     * locale.
     *
     * @return array<string, array{Field, mixed, mixed, string}>
     */
    public static function fields(): array
    {
        return [
            'relation' => [Relation::make('author')->resource('people'), '1', '404', 'author.en'],
            'multiple relation' => [Relation::make('authors')->resource('people')->multiple(), ['1', ['id' => '2']], ['1', '404'], 'authors.en.1'],
            'url' => [Url::make('website'), 'https://example.com', 'javascript:alert(1)', 'website.en'],
            'link' => [Link::make('cta'), ['type' => 'url', 'url' => 'https://example.com'], ['type' => 'url', 'url' => 'javascript:alert(1)'], 'cta.en.url'],
            'link to a page' => [Link::make('cta')->pages('pages'), ['type' => 'page', 'page' => '1'], ['type' => 'page', 'page' => '404'], 'cta.en.page'],
            'embed' => [Embed::make('video'), ['url' => 'https://example.com/video'], ['url' => 'ftp://example.com/video'], 'video.en.url'],
            'custom field' => [self::customField(), ['code' => 'a'], ['code' => 'z'], 'custom.en.code'],
        ];
    }

    #[DataProvider('fields')]
    public function test_a_field_that_is_not_localized_checks_its_value(Field $field, mixed $valid, mixed $invalid, string $error): void
    {
        $key = preg_replace('/\.en(?=\.|$)/', '', $error);

        $this->assertSame([], $this->errors($field, [$field->name() => $valid]));
        $this->assertSame([$key], array_keys($this->errors($field, [$field->name() => $invalid])));
    }

    #[DataProvider('fields')]
    public function test_a_localized_field_checks_the_value_of_each_locale(Field $field, mixed $valid, mixed $invalid, string $error): void
    {
        $field->localized();

        $this->assertSame([], $this->errors($field, [$field->name() => ['fr' => $valid, 'en' => $valid]]));
        $this->assertSame([], $this->errors($field, [$field->name() => ['fr' => $valid, 'en' => null]]));
        $this->assertSame([$error], array_keys($this->errors($field, [$field->name() => ['fr' => $valid, 'en' => $invalid]])));
    }

    public function test_a_field_with_the_trait_checks_each_rule_once(): void
    {
        $field = Link::make('cta')->localized();
        $rules = new RuleSet;
        $field->collectRules($rules, 'cta', ['en' => ['type' => 'url', 'url' => 'https://example.com']], [], '', new ValidationContext(locales: ['en']));

        $this->assertCount(1, array_filter($rules->rules()['cta.en.url'] ?? [], fn (mixed $rule): bool => $rule === 'required'));
    }

    /**
     * A field of a site, whose value has a part with its own rule.
     */
    private static function customField(): Field
    {
        return new class('custom') extends Field
        {
            public function type(): string
            {
                return 'custom';
            }

            protected function valueRules(ValidationContext $context): array
            {
                return ['array'];
            }

            protected function collectNestedRules(RuleSet $rules, string $path, mixed $value, ValidationContext $context): void
            {
                if (is_array($value)) {
                    $rules->add($path.'.code', ['required', 'in:a,b']);
                }
            }
        };
    }
}
