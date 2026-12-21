<?php

namespace Panneau\Actions;

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Panneau\Uploads\Upload;

/**
 * The validated parameters of an action.
 */
final readonly class ActionValues
{
    /**
     * @param  array<string, mixed>  $values
     * @param  (Closure(mixed): ?Upload)|null  $uploads  Resolves an upload reference for the user.
     */
    public function __construct(
        private array $values = [],
        private ?Closure $uploads = null,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->values, $key, $default);
    }

    public function has(string $key): bool
    {
        return Arr::has($this->values, $key);
    }

    public function boolean(string $key, bool $default = false): bool
    {
        return filter_var($this->get($key, $default), FILTER_VALIDATE_BOOLEAN);
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->get($key, $default);

        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * The completed upload that a parameter references (`{ "upload": "upl_…" }`), such as the
     * file of an import, or null. Read it with `readStream()`.
     */
    public function upload(string $key): ?Upload
    {
        return $this->uploads !== null ? ($this->uploads)($this->get($key)) : null;
    }

    /**
     * The file of a parameter, such as the file of an import, or null: a direct upload that the
     * parameter references, or a file sent in the request (`multipart/form-data`, without direct
     * uploads). Read it with `readStream()` or `contents()`. Null for a parameter that holds
     * several files (`multiple()`): read each one at its index, `file('files.0')`.
     */
    public function file(string $key): ?ActionFile
    {
        $value = $this->get($key);
        if ($value instanceof UploadedFile) {
            return $value->isValid() ? ActionFile::fromRequest($value) : null;
        }
        $upload = $this->upload($key);

        return $upload !== null ? ActionFile::fromUpload($upload) : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->values;
    }
}
