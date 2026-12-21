<?php

namespace Panneau\Actions;

use Illuminate\Http\UploadedFile;
use Panneau\Uploads\Upload;
use RuntimeException;

/**
 * The file of an action parameter, whether the browser uploaded it to storage first (a direct
 * upload, `{ "upload": "upl_…" }`) or sent it in the request (`multipart/form-data`, without
 * direct uploads). Read it with `readStream()` or `contents()`. Nothing keeps it after the run:
 * copy what you keep.
 */
final readonly class ActionFile
{
    private function __construct(
        public string $name,
        public ?string $mime,
        public ?int $size,
        private Upload|UploadedFile $source,
    ) {}

    /**
     * @internal
     */
    public static function fromUpload(Upload $upload): self
    {
        return new self($upload->name ?? basename($upload->path), $upload->mime, $upload->size, $upload);
    }

    /**
     * @internal
     */
    public static function fromRequest(UploadedFile $file): self
    {
        $size = $file->getSize();

        return new self($file->getClientOriginalName(), $file->getMimeType(), $size !== false ? $size : null, $file);
    }

    /**
     * Reads the file.
     *
     * @return resource
     *
     * @throws RuntimeException When the file can't be read.
     */
    public function readStream()
    {
        $stream = $this->source instanceof Upload
            ? $this->source->readStream()
            : @fopen($this->source->getRealPath() ?: $this->source->getPathname(), 'rb');
        if (! is_resource($stream)) {
            throw new RuntimeException(sprintf('The file "%s" can not be read.', $this->name));
        }

        return $stream;
    }

    /**
     * The contents of the file, for a small one such as a CSV.
     *
     * @throws RuntimeException When the file can't be read.
     */
    public function contents(): string
    {
        $stream = $this->readStream();
        try {
            $contents = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
        if ($contents === false) {
            throw new RuntimeException(sprintf('The file "%s" can not be read.', $this->name));
        }

        return $contents;
    }
}
