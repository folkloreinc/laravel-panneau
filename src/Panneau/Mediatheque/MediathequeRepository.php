<?php

namespace Panneau\Mediatheque;

use Closure;
use Folklore\Mediatheque\Contracts\Mediatheque;
use Folklore\Mediatheque\Contracts\Models\Media as MediaContract;
use Folklore\Mediatheque\Exceptions\FileRejected;
use Folklore\Mediatheque\Exceptions\MediaInUse;
use Folklore\Mediatheque\Ingest\Source;
use Folklore\Mediatheque\Support\Models;
use Folklore\Mediatheque\Testing\Models\FakeMedia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;
use Panneau\Exceptions\ItemInUseException;
use Panneau\Query\Sort;
use Panneau\Repositories\SoftDeletingEloquentRepository;
use Panneau\Resources\Duplication;
use Panneau\Resources\MediaResource;
use Throwable;
use WeakMap;

/**
 * The repository of a library on `laravel-mediatheque` 2: its items are the mediatheque's media,
 * of the model set in `mediatheque.models.media`.
 *
 * - **Making a media** ingests the file of the `file` value with `Mediatheque::ingest()`, with
 *   the scalar values of the scope as the media's attributes (a tenant column, for example), and
 *   the `name` value as its name. The other values are then set like `EloquentRepository` does.
 *   A file the mediatheque refuses, or of a type outside the scope's `type`, is a `422` on
 *   `file`, and leaves neither a row nor a file.
 * - **Replacing the file** of a media replaces its original with `Mediatheque::replaceOriginal()`:
 *   the media keeps its uid, so its references keep working, and the mediatheque processes it
 *   again (its `status` is `pending`). A file the mediatheque refuses, of another type than the
 *   media's, or outside the scope's `type`, is a `422` on `file`, and leaves the media and its
 *   files as they were. The original sent back as the item gave it is kept.
 * - Lists, filters (`type`), search, scope, trash and restore are those of the Eloquent model.
 *   Media can't be duplicated.
 * - **A media in use** (attached to a model, `MediaInUse`) isn't deleted: `delete()` throws
 *   `ItemInUseException`, so `delete` skips it with the reason `in_use`.
 * - **Tests** ingest for real, on a fake disk and with `Bus::fake()`: the media of
 *   `Mediatheque::fake()` live in memory, and are refused.
 *
 * Extend it to change how files are ingested (`ingest()`: visibility, pipeline) or replaced
 * (`replace()`: options, type changes), and return the subclass from the library's
 * `repository()`.
 *
 * @extends SoftDeletingEloquentRepository<Model&MediaContract>
 */
class MediathequeRepository extends SoftDeletingEloquentRepository
{
    /**
     * The constraints of the scope each media was found in, for a replaced original.
     *
     * @var WeakMap<Model, array<string, list<mixed>>>
     */
    private WeakMap $constraints;

    /**
     * @param  class-string<Model&MediaContract>|null  $model  The media model. Defaults to the
     *                                                         mediatheque's `models.media`.
     */
    public function __construct(?string $model = null)
    {
        if (! interface_exists(Mediatheque::class)) {
            throw new LogicException('A media library on the mediatheque needs folklore/laravel-mediatheque ^2.0.');
        }
        parent::__construct($model ?? Models::media());
        $this->constraints = new WeakMap;
    }

    public function find(string $id, array $scope): ?object
    {
        $media = parent::find($id, $scope);
        if ($media instanceof Model) {
            $this->constraints[$media] = array_filter($scope, self::isConstraint(...));
        }

        return $media;
    }

    public function create(array $values, array $scope): object
    {
        $source = $values[MediaResource::FILE] ?? null;
        if (! $source instanceof Source) {
            throw ValidationException::withMessages([MediaResource::FILE => __('The :attribute field is required.', ['attribute' => MediaResource::FILE])]);
        }
        unset($values[MediaResource::FILE]);
        $name = is_string($values['name'] ?? null) && $values['name'] !== '' ? $values['name'] : null;
        if ($name === null) {
            // The media is named after its file
            unset($values['name']);
        }
        $attributes = array_filter($scope, fn (mixed $value): bool => ! self::isConstraint($value));
        $constraints = array_filter($scope, self::isConstraint(...));

        $original = null;
        try {
            return $this->newModel()->getConnection()->transaction(function () use ($source, $name, $attributes, $constraints, $values, &$original): Model {
                $model = $this->ensureIngested($this->ingest($source, $name, $attributes));
                $original = $model->original();
                $this->checkConstraints($model, $constraints);
                if (count($values) > 0) {
                    $this->fill($model, $values);
                    $model->save();
                    $this->syncRelations($model, $values);
                }

                return $model->refresh()->load('mediaFiles');
            });
        } catch (FileRejected $exception) {
            throw ValidationException::withMessages([MediaResource::FILE => $exception->getMessage()]);
        } catch (Throwable $exception) {
            // The rows are rolled back; the original was stored before them.
            if ($original !== null && $original->source() !== null && $original->path() !== null) {
                Storage::disk($original->source())->delete($original->path());
            }

            throw $exception;
        }
    }

    public function update(object $item, array $values): object
    {
        if (! array_key_exists(MediaResource::FILE, $values)) {
            return parent::update($item, $values);
        }
        $source = $values[MediaResource::FILE];
        unset($values[MediaResource::FILE]);
        if ($source instanceof KeptOriginal) {
            return parent::update($item, $values);
        }
        if (! $source instanceof Source) {
            throw ValidationException::withMessages([MediaResource::FILE => __('The :attribute field is required.', ['attribute' => MediaResource::FILE])]);
        }
        $media = $this->ensureModel($item);
        $constraints = $this->constraints[$media] ?? [];
        $previous = $media->original()?->path();

        $original = null;
        try {
            return $this->newModel()->getConnection()->transaction(function () use ($media, $source, $constraints, $values, &$original): Model {
                $model = $this->ensureIngested($this->replace($media, $source));
                $original = $model->original();
                $this->checkConstraints($model, $constraints);

                return parent::update($model, $values)->load('mediaFiles');
            });
        } catch (FileRejected $exception) {
            throw ValidationException::withMessages([MediaResource::FILE => $exception->getMessage()]);
        } catch (Throwable $exception) {
            // The rows are rolled back; the new original was stored before them.
            if ($original !== null && $original->source() !== null && $original->path() !== null && $original->path() !== $previous) {
                Storage::disk($original->source())->delete($original->path());
            }

            throw $exception;
        }
    }

    /**
     * Refuses a media that a model uses, as the mediatheque does, with `ItemInUseException`.
     */
    public function delete(object $item): void
    {
        try {
            parent::delete($item);
        } catch (MediaInUse $exception) {
            throw new ItemInUseException($item, $exception->getMessage(), $exception);
        }
    }

    public function checkDuplication(Duplication $duplication): void
    {
        throw new LogicException('A media of the mediatheque can\'t be duplicated.');
    }

    public function duplicate(object $item, array $scope, Duplication $duplication, array $values = [], ?Closure $before = null, ?Closure $after = null): object
    {
        throw new LogicException('A media of the mediatheque can\'t be duplicated.');
    }

    /**
     * Ingests a file. Override it to choose the visibility or the pipeline of the media.
     *
     * @param  array<string, mixed>  $attributes  The scalar values of the scope.
     */
    protected function ingest(Source $source, ?string $name, array $attributes): MediaContract
    {
        return app(Mediatheque::class)->ingest($source, name: $name, attributes: $attributes);
    }

    /**
     * Replaces the original of a media. Override it to choose the options of the new original
     * (`IngestOptions`: pipeline, source) or to allow a file of another type
     * (`allowTypeChange: true`); the default refuses it.
     */
    protected function replace(MediaContract $media, Source $source): MediaContract
    {
        $mediatheque = app(Mediatheque::class);
        // A project can still require an alpha of the mediatheque before replaceOriginal()
        // @phpstan-ignore function.alreadyNarrowedType
        if (! method_exists($mediatheque, 'replaceOriginal')) {
            throw ValidationException::withMessages([MediaResource::FILE => __('Replacing the file of a media needs folklore/laravel-mediatheque 2.0.0-alpha.5 or later.')]);
        }

        return $mediatheque->replaceOriginal($media, $source);
    }

    /**
     * The ingested media, as a model of the repository. `Mediatheque::fake()` keeps its media in
     * memory, so a library can't use it.
     *
     * @return Model&MediaContract
     */
    private function ensureIngested(MediaContract $media): Model
    {
        if ($media instanceof FakeMedia) {
            throw new LogicException(sprintf(
                'A media library stores its media in the database, as %s, and Mediatheque::fake() keeps them in memory. '
                .'Test media libraries with a real ingest, on Storage::fake() and with Bus::fake().',
                $this->model,
            ));
        }

        return $this->ensureModel($media);
    }

    /**
     * The media and their files, in one query.
     *
     * @internal
     */
    protected function scoped(array $scope): Builder
    {
        return parent::scoped($scope)->with('mediaFiles');
    }

    /**
     * The `createdAt` sort is on the creation column of the media.
     *
     * @internal
     */
    protected function applySort(Builder $builder, Sort $sort): void
    {
        if ($sort->field === MediathequeResource::CREATED_AT) {
            $builder->orderBy($builder->getModel()->getQualifiedCreatedAtColumn(), $sort->direction->value);

            return;
        }
        parent::applySort($builder, $sort);
    }

    /**
     * Refuses a media outside the lists of the scope, such as its media types.
     *
     * @param  array<string, list<mixed>>  $constraints
     */
    private function checkConstraints(Model $model, array $constraints): void
    {
        foreach ($constraints as $column => $allowed) {
            $value = $model->getAttribute($column);
            if (! in_array($value instanceof \BackedEnum ? $value->value : $value, $allowed, true)) {
                throw ValidationException::withMessages([MediaResource::FILE => $column === MediaResource::TYPE
                    ? __('The :attribute must be a file of type: :types.', ['attribute' => MediaResource::FILE, 'types' => implode(', ', array_filter($allowed, is_string(...)))])
                    : __('The :attribute is outside this library.', ['attribute' => MediaResource::FILE])]);
            }
        }
    }
}
