<?php

namespace Panneau\Tests\Unit\Fields\Traversal;

use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Link;
use Panneau\Fields\Media;
use Panneau\Fields\Relation;
use Panneau\Fields\Text;
use Panneau\Fields\Traversal\Traversal;
use Panneau\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * How the value of a localized field is read when it isn't sure that it is keyed by locale
 * (decision 0034): a heuristic, with collisions when a key of the value is also a configured
 * locale. Here the locales are `fr`, `en` and `id` (Indonesian), and `id` is a key of a
 * reference. `localized(strict: true)` is the way out: every array is keyed by locale.
 */
class LocaleCollisionTest extends TestCase
{
    private const LOCALES = ['fr', 'en', 'id'];

    /**
     * @return iterable<string, array{callable(): Field, mixed, bool, bool}> The field, a stored value, whether it is read as keyed by locale, and whether it is with `strict`.
     */
    public static function values(): iterable
    {
        $link = ['type' => 'url', 'url' => 'https://example.com'];
        $types = [
            'relation' => fn (): Field => Relation::make('leaf'),
            'media' => fn (): Field => Media::make('leaf'),
            'link' => fn (): Field => Link::make('leaf'),
        ];
        foreach ($types as $type => $make) {
            // The collision: an object with an `id` is read as a value in Indonesian
            yield $type.', an object with an id' => [$make, ['id' => '3'], true, true];
            yield $type.', an id' => [$make, '3', false, false];
            yield $type.', a list of ids' => [$make, ['3', '4'], false, true];
            yield $type.', keyed by locale' => [$make, ['fr' => '3'], true, true];
            yield $type.', empty' => [$make, [], true, true];
            yield $type.', null' => [$make, null, false, false];
        }
        yield 'link, one link' => [$types['link'], $link, false, true];
        yield 'link, a link per locale' => [$types['link'], ['fr' => $link, 'en' => null], true, true];

        $group = fn (): Field => Group::make('leaf')->fields([Text::make('fr'), Text::make('title')]);
        // The collision: a group with a field named as a locale is read as keyed by locale
        yield 'group, with a field named fr' => [$group, ['fr' => 'Bonjour', 'title' => 'Hello'], true, true];
        yield 'group, without it' => [$group, ['title' => 'Hello'], false, true];
        yield 'group, a group per locale' => [$group, ['fr' => ['title' => 'Bonjour']], true, true];
    }

    #[DataProvider('values')]
    public function test_a_value_is_read_as_keyed_by_locale_or_as_one_value(callable $make, mixed $value, bool $keyed, bool $keyedWhenStrict): void
    {
        $traversal = new Traversal(self::LOCALES);

        $this->assertSame($keyed ? $value : null, $traversal->localeValues($make()->localized(), $value));
        $this->assertSame($keyedWhenStrict ? $value : null, $traversal->localeValues($make()->localized(strict: true), $value));
        // A field that isn't localized has one value, whatever its keys
        $this->assertNull($traversal->localeValues($make(), $value));
    }

    public function test_a_value_read_as_one_value_is_serialized_whole(): void
    {
        $this->app->bind(Traversal::class, fn (): Traversal => new Traversal(self::LOCALES));
        $field = Relation::make('leaf')->multiple()->localized();

        $this->assertSame(['3', '4'], $field->serialize(['3', '4']));
        $this->assertSame(['fr' => ['3'], 'en' => null], $field->serialize(['fr' => ['3'], 'en' => null]));
    }
}
