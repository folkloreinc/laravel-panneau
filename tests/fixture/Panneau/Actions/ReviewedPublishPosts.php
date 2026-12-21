<?php

namespace TestApp\Panneau\Actions;

use Illuminate\Support\Collection;
use Panneau\Actions\ActionReview;
use Panneau\Actions\ActionValues;

/**
 * Publishes posts, and says which before it does (panneau-js decision 0144): a review on a
 * selection.
 */
class ReviewedPublishPosts extends PublishPosts
{
    public function supportsReview(): bool
    {
        return true;
    }

    public function review(Collection $items, ActionValues $values, ActionReview $review): ActionReview
    {
        $review->columns(['title' => 'Title', 'resource' => 'Resource']);
        foreach ($items as $post) {
            $row = ['title' => $post->title, 'resource' => $this->context()->resource->id()];
            $post->title === '' ? $review->failed($row, 'The title is required.') : $review->row($row);
        }

        return $review;
    }
}
