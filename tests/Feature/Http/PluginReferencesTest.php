<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Panneau\Contracts\Fields\NestsFields;
use Panneau\Contracts\Fields\ReferencesItems;
use Panneau\Contracts\Resources\References;
use Panneau\Fields\Concerns\WalksFieldSets;
use Panneau\Fields\Field;
use Panneau\Fields\Relation;
use Panneau\Fields\Repeater;
use Panneau\Fields\Traversal\FieldSet;
use Panneau\Fields\Traversal\Traversal;
use Panneau\Fields\Traversal\Visitors\ConvertReferences;
use Panneau\Fields\Traversal\Visitors\QueueReferences;
use Panneau\Media\MediaReferences;
use Panneau\Media\NoReferences;
use Panneau\Resources\ResourceRegistry;
use Panneau\Support\Facade as Panneau;
use TestApp\Models\Author;
use TestApp\Panneau\Resources\AuthorsResource;

/**
 * The fields of a plugin get references at every level (decision 0034, #341): a field that
 * holds references implements `ReferencesItems`, and a field that holds fields says so with
 * `NestsFields`. Neither extends a field of the package.
 */
class PluginReferencesTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Panneau::allowWithoutPolicies();
    }

    /**
     * A field of a plugin that keeps the id of an author under `by`.
     */
    private static function signature(string $name): Field
    {
        return new class($name) extends Field implements ReferencesItems
        {
            public function type(): string
            {
                return 'signature';
            }

            public function queueReferences(mixed $value, References $references): void
            {
                $authors = $references->resource(AuthorsResource::class);
                if ($authors !== null && is_array($value) && is_string($value['by'] ?? null)) {
                    $references->queue($authors, $value['by']);
                }
            }

            public function withReferences(mixed $value, References $references): mixed
            {
                $authors = $references->resource(AuthorsResource::class);
                if ($authors === null || ! is_array($value) || ! is_string($value['by'] ?? null)) {
                    return $value;
                }
                $author = $references->item($authors, $value['by']);

                return [...$value, 'by' => $author !== null ? $references->reference($authors, $author) : ['id' => $value['by']]];
            }
        };
    }

    /**
     * A container of a plugin: two columns of fields.
     *
     * @param  list<Field>  $fields
     */
    private static function columns(string $name, array $fields): Field
    {
        return new class($name, $fields) extends Field implements NestsFields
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
        };
    }

    /**
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function withReferences(array $fields, array $values, ?References $references = null): array
    {
        $registry = $this->app->make(ResourceRegistry::class);
        $traversal = new Traversal(['fr', 'en']);
        if ($references instanceof MediaReferences) {
            $traversal->walk($fields, $values, new QueueReferences($references));
            $references->loadQueued();
        }

        return $traversal->map($fields, $values, new ConvertReferences($references ?? new NoReferences($registry)));
    }

    public function test_the_fields_of_a_plugin_get_references_at_every_level(): void
    {
        $ada = Author::query()->create(['name' => 'Ada']);
        $grace = Author::query()->create(['name' => 'Grace']);
        $fields = [
            self::signature('signed'),
            self::columns('columns', [
                Relation::make('author')->resource(AuthorsResource::class)->localized(),
                Repeater::make('notes')->fields([self::signature('signed')]),
            ]),
        ];
        $values = [
            'signed' => ['by' => (string) $ada->id, 'at' => '2026-12-02'],
            'columns' => [
                'author' => ['fr' => (string) $grace->id, 'en' => null],
                'notes' => [['signed' => ['by' => (string) $grace->id]], ['signed' => ['by' => '999']]],
            ],
        ];
        $references = new MediaReferences($this->app->make(ResourceRegistry::class), Request::create('/'));

        DB::enableQueryLog();
        $converted = $this->withReferences($fields, $values, $references);
        $queries = count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_starts_with($query['query'], 'select *')));
        DB::disableQueryLog();

        $this->assertSame([
            'signed' => ['by' => ['id' => (string) $ada->id, 'label' => 'Ada'], 'at' => '2026-12-02'],
            'columns' => [
                'author' => ['fr' => ['id' => (string) $grace->id, 'label' => 'Grace'], 'en' => null],
                'notes' => [
                    ['signed' => ['by' => ['id' => (string) $grace->id, 'label' => 'Grace']]],
                    ['signed' => ['by' => ['id' => '999']]],
                ],
            ],
        ], $converted);
        // The authors of every level, found at once
        $this->assertSame(1, $queries);
    }

    public function test_without_the_references_of_a_request_ids_stay_ids(): void
    {
        $ada = Author::query()->create(['name' => 'Ada']);
        $fields = [self::columns('columns', [Relation::make('author')->resource(AuthorsResource::class), self::signature('signed')])];

        DB::enableQueryLog();
        $converted = $this->withReferences($fields, ['columns' => ['author' => (string) $ada->id, 'signed' => ['by' => (string) $ada->id]]]);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(['columns' => ['author' => ['id' => (string) $ada->id], 'signed' => ['by' => ['id' => (string) $ada->id]]]], $converted);
        $this->assertSame(0, $queries);
    }
}
