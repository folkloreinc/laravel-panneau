<?php

namespace Panneau\Resources;

/**
 * A reference to an item of a resource, as relations and the pages of links show it.
 *
 * @internal
 */
final class ItemReference
{
    /**
     * The id of the item, its title as `label`, and its subtitle (`itemSubtitle`) as
     * `description`, which the card of a selected relation shows.
     *
     * @return array{id: string, label?: string|null, description?: string}|null
     */
    public static function of(ResourceRegistry $resources, ?Resource $related, object $item): ?array
    {
        if ($related === null) {
            $id = data_get($item, 'id');

            return is_scalar($id) ? ['id' => (string) $id] : null;
        }
        $reference = ['id' => $resources->repository($related)->id($item)];
        $title = $related->itemTitle();
        $titleField = $title !== null ? $related->field($title) : null;
        if ($titleField !== null) {
            // A text: a localized title gives the text of the current locale, or the first one
            $label = $titleField->resolve($item);
            if (is_array($label)) {
                $localized = $label[app()->getLocale()] ?? null;
                $label = is_string($localized) && $localized !== '' ? $localized : collect($label)->first(fn (mixed $text): bool => is_string($text) && $text !== '');
            }
            $reference['label'] = is_scalar($label) ? (string) $label : null;
        }
        $subtitle = $related->itemSubtitle();
        $subtitleField = $subtitle !== null ? $related->field($subtitle) : null;
        $description = $subtitleField?->resolve($item);
        if (is_string($description) && $description !== '') {
            $reference['description'] = $description;
        }

        return $reference;
    }
}
