<?php

namespace TestApp\Panneau\Resources;

use Panneau\Fields\Field;
use Panneau\Resources\Resource;
use TestApp\Models\Article;

/**
 * A resource whose fields a test sets: one case of the matrix of nested fields (decision 0034).
 */
class MatrixResource extends Resource
{
    /** @var array<class-string, list<Field>> The fields of each class: a resource keeps its fields. */
    public static array $matrixFields = [];

    public function model(): string
    {
        return Article::class;
    }

    public function fields(): array
    {
        return self::$matrixFields[static::class] ?? [];
    }
}
