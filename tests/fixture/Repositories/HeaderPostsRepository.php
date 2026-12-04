<?php

namespace TestApp\Repositories;

use Panneau\Contracts\Repositories\FindsItemHeaders;
use Panneau\Exceptions\SourceUnavailableException;
use Panneau\Fields\Field;
use Panneau\Repositories\EloquentRepository;
use TestApp\Models\Post;

/**
 * Posts whose `find()` stands for a costly read, with a light one for the page of an item
 * (panneau-js decision 0123), which leaves out the heavy columns: it counts both, and fails like
 * a source that is down when asked.
 *
 * @extends EloquentRepository<Post>
 */
class HeaderPostsRepository extends EloquentRepository implements FindsItemHeaders
{
    public static int $finds = 0;

    public static int $headers = 0;

    /**
     * The names of the fields of the last `findHeader()`.
     *
     * @var list<string>
     */
    public static array $fields = [];

    /**
     * The scope of the last `findHeader()`.
     *
     * @var array<string, mixed>
     */
    public static array $scope = [];

    public static bool $unavailable = false;

    /**
     * The columns that `findHeader()` leaves out.
     *
     * @var list<string>
     */
    public static array $without = ['body', 'blocks'];

    public function __construct()
    {
        parent::__construct(Post::class);
    }

    public static function reset(): void
    {
        self::$finds = 0;
        self::$headers = 0;
        self::$fields = [];
        self::$scope = [];
        self::$unavailable = false;
        self::$without = ['body', 'blocks'];
    }

    public function find(string $id, array $scope): ?object
    {
        self::$finds++;

        return parent::find($id, $scope);
    }

    public function findHeader(string $id, array $scope, array $fields): ?object
    {
        self::$headers++;
        self::$fields = array_map(fn (Field $field): string => $field->name(), $fields);
        self::$scope = $scope;
        if (self::$unavailable) {
            throw new SourceUnavailableException('The store of the posts is down.');
        }

        // Within the scope, without the long texts that neither the header nor the policies read
        return $this->findWithout($id, $scope, self::$without);
    }
}
