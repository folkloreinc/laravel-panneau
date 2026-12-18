<?php

namespace TestApp\Media;

use TestApp\Models\Asset;

/**
 * An object of the app that isn't a media item: a media placed somewhere, with its edits for
 * that use, as an entity of a site would hold it.
 */
final class PlacedImage
{
    /**
     * @param  array<string, mixed>|null  $edits
     * @param  int|null  $id  The id of the placement itself, not of its media.
     */
    public function __construct(
        private readonly Asset $asset,
        private readonly ?array $edits = null,
        public readonly ?int $id = null,
    ) {}

    public function asset(): Asset
    {
        return $this->asset;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function edits(): ?array
    {
        return $this->edits;
    }
}
