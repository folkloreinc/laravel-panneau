<?php

namespace TestApp\Panneau\Resources;

use Illuminate\Support\Collection;
use Panneau\Actions\DeletesWith;
use TestApp\Models\Document;

/**
 * Documents, with a trash, whose delete offers their comments, checked, by a filter of the
 * comments, and their copies, by a closure (panneau-js decision 0137).
 */
class DocumentsWithCommentsResource extends DocumentsTrashResource
{
    public function deletesWith(): array
    {
        return [
            DeletesWith::filter('comments', 'document_uid')->checked(),
            DeletesWith::using(
                'documents',
                fn (Collection $documents): Collection => Document::query()
                    ->whereIn('name', $documents->map(fn (Document $document): string => $document->name.' (copy)'))
                    ->get(),
                'copies',
            )->label('Copies'),
        ];
    }
}
