<?php

namespace Panneau\Tests\Unit\Protocol;

use Panneau\Tests\TestCase;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Makes sure the check of the values of items against the definition (#344), which every
 * feature test applies to the items of the API, does fail.
 */
class ValidatesItemValuesTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function definition(): array
    {
        $reference = ['name' => 'author', 'type' => 'relation', 'resource' => 'authors'];

        return [
            'locales' => ['fr', 'en'],
            'blockTypeSets' => [
                'blocks' => [
                    ['id' => 'quote', 'label' => 'Quote', 'fields' => [['name' => 'text', 'type' => 'text', 'localized' => true], $reference]],
                ],
            ],
            'resources' => [[
                'id' => 'pages',
                'fields' => [
                    ['name' => 'title', 'type' => 'text', 'localized' => true],
                    ['name' => 'count', 'type' => 'number'],
                    ['name' => 'published', 'type' => 'boolean'],
                    ['name' => 'tags', 'type' => 'tags'],
                    $reference,
                    ['name' => 'authors', 'type' => 'relation', 'resource' => 'authors', 'multiple' => true, 'localized' => true],
                    ['name' => 'image', 'type' => 'image'],
                    ['name' => 'link', 'type' => 'link'],
                    ['name' => 'seo', 'type' => 'group', 'fields' => [['name' => 'description', 'type' => 'textarea', 'localized' => true]]],
                    ['name' => 'items', 'type' => 'repeater', 'fields' => [['name' => 'label', 'type' => 'text']]],
                    ['name' => 'blocks', 'type' => 'repeater', 'typeSet' => 'blocks'],
                    ['name' => 'sections', 'type' => 'repeater', 'types' => [
                        ['id' => 'text', 'label' => 'Text', 'fields' => [['name' => 'body', 'type' => 'richtext']]],
                    ]],
                ],
                'types' => [
                    ['id' => 'event', 'fields' => [['name' => 'starts_on', 'type' => 'date']]],
                ],
            ], [
                // Without types, as the definitions the tests build give them
                'id' => 'products',
                'fields' => [['name' => 'type', 'type' => 'select']],
                'types' => [],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function item(): array
    {
        return [
            'id' => '1',
            'version' => null,
            'abilities' => ['update' => true],
            'type' => 'event',
            'starts_on' => '2026-12-02',
            'title' => ['fr' => 'Titre', 'en' => 'Title'],
            'count' => 3,
            'published' => true,
            'tags' => ['a', 'b'],
            'author' => ['id' => '12', 'label' => 'Ada', 'description' => 'Writer'],
            'authors' => ['fr' => [['id' => '12', 'label' => 'Ada']], 'en' => []],
            'image' => ['id' => 'med_1', 'resource' => 'images', 'label' => 'Portrait'],
            'link' => ['type' => 'url', 'url' => 'https://example.com'],
            'seo' => ['description' => ['fr' => 'Résumé']],
            'items' => [['label' => 'One']],
            'blocks' => [['type' => 'quote', 'text' => ['en' => 'Hi'], 'author' => null]],
            'sections' => [['type' => 'text', 'body' => '<p>Hi</p>']],
            // A value that toItem() adds
            'when' => 'On 2026-12-02',
        ];
    }

    public function test_an_item_of_the_right_shape_passes(): void
    {
        $this->assertItemMatchesDefinition(self::definition(), 'pages', self::item());
    }

    public function test_empty_values_pass(): void
    {
        $this->assertItemMatchesDefinition(self::definition(), 'pages', [
            'id' => '1', 'version' => null, 'abilities' => [],
            'title' => [], 'author' => null, 'authors' => null, 'tags' => [], 'items' => [], 'seo' => [],
        ]);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function wrongValues(): array
    {
        return [
            'a localized value as a list' => [['title' => ['Titre', 'Title']], 'pages[0].title: a localized value is an object keyed by locale'],
            'a localized value as a string' => [['title' => 'Title'], 'pages[0].title: a localized value is an object keyed by locale'],
            'a value in a locale that is not one' => [['title' => ['de' => 'Titel']], 'de is not a locale of the definition'],
            'a relation as a bare id' => [['author' => '12'], 'pages[0].author: a relation value is a reference'],
            'a reference with a localized label' => [['author' => ['id' => '12', 'label' => ['fr' => 'Ada']]], 'pages[0].author: a relation value is a reference'],
            'a multiple relation as one reference' => [['authors' => ['fr' => ['id' => '12']]], 'pages[0].authors.fr: a relation value is a list'],
            'references in a locale as bare ids' => [['authors' => ['fr' => ['12']]], 'pages[0].authors.fr.0: a relation value is a reference'],
            'a media as a bare id' => [['image' => 'med_1'], 'pages[0].image: a image value is MediaReference'],
            'a link of the wrong shape' => [['link' => ['url' => 'https://example.com']], 'pages[0].link: a link value is LinkValue'],
            'a number as a string' => [['count' => '3'], 'pages[0].count: a number value is a number'],
            'a boolean as a number' => [['published' => 1], 'pages[0].published: a boolean value is a boolean'],
            'tags as a string' => [['tags' => 'a'], 'pages[0].tags: a tags value is a list'],
            'a localized value in a group' => [['seo' => ['description' => 'Résumé']], 'pages[0].seo.description: a localized value is an object keyed by locale'],
            'a value of no field in a group' => [['seo' => ['keywords' => 'a']], 'pages[0].seo.keywords: a value of no field'],
            'a group as a list' => [['seo' => [['description' => []]]], 'pages[0].seo: an object of values, not a list'],
            'a repeater as an object' => [['items' => ['label' => 'One']], 'pages[0].items: a repeater value is a list'],
            'a value of the wrong shape in a repeater' => [['items' => [['label' => ['One']]]], 'pages[0].items.0.label: a text value is a string'],
            'a block without a type' => [['blocks' => [['text' => ['en' => 'Hi']]]], 'pages[0].blocks.0: a block has a type'],
            'a block of a type of no set' => [['blocks' => [['type' => 'image']]], 'pages[0].blocks.0: no block type "image"'],
            'a localized value as a list in a block' => [['blocks' => [['type' => 'quote', 'text' => ['Hi']]]], 'pages[0].blocks.0.text: a localized value is an object keyed by locale'],
            'a relation as a bare id in a block' => [['blocks' => [['type' => 'quote', 'author' => '12']]], 'pages[0].blocks.0.author: a relation value is a reference'],
            'a value of the wrong shape in a typed block' => [['sections' => [['type' => 'text', 'body' => ['<p>Hi</p>']]]], 'pages[0].sections.0.body: a richtext value is a string'],
            'a value of a field of the item\'s type' => [['starts_on' => 20261202], 'pages[0].starts_on: a date value is a string'],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     */
    #[DataProvider('wrongValues')]
    public function test_a_value_of_the_wrong_shape_fails(array $values, string $message): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage($message);

        $this->assertItemMatchesDefinition(self::definition(), 'pages', [...self::item(), ...$values], 'pages[0]');
    }

    public function test_a_field_named_type_in_a_resource_without_types_is_a_value(): void
    {
        $this->assertItemMatchesDefinition(self::definition(), 'products', ['id' => '1', 'version' => null, 'abilities' => [], 'type' => 'book']);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('products[0].type: a select value is the value of an option');
        $this->assertItemMatchesDefinition(self::definition(), 'products', ['id' => '1', 'version' => null, 'abilities' => [], 'type' => ['book']], 'products[0]');
    }

    public function test_an_item_of_a_type_the_resource_does_not_have_fails(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('no type "news" in resource pages');

        $this->assertItemMatchesDefinition(self::definition(), 'pages', [...self::item(), 'type' => 'news'], 'pages[0]');
    }
}
