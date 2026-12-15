<?php

namespace TestApp\Panneau\Resources;

use Panneau\Fields\Number;
use Panneau\Fields\Text;
use Panneau\Lists\Filters\RelationFilter;
use Panneau\Lists\ResourceList;
use Panneau\Resources\Resource;
use TestApp\Models\Comment;

/**
 * The comments of posts and documents, with a trash. Its list is filtered on a post (`post_id`,
 * several at once) or a document (`document_uid`, one at a time, or `document`, by the relation), without a control: the filters
 * by which posts and documents find the comments that go with them (panneau-js decision 0137).
 */
class CommentsResource extends Resource
{
    public function id(): string
    {
        return 'comments';
    }

    public function model(): string
    {
        return Comment::class;
    }

    public function itemTitle(): ?string
    {
        return 'body';
    }

    public function fields(): array
    {
        return [
            Text::make('body')->required(),
            Number::make('post_id'),
            Text::make('document_uid'),
        ];
    }

    public function list(ResourceList $list): ResourceList
    {
        return $list->filters([
            RelationFilter::make('post_id')->resource('posts')->multiple()->withoutControl(),
            RelationFilter::make('document_uid')->resource('documents')->withoutControl(),
            // By the relation `document`, applied as a whereHas()
            RelationFilter::make('document')->resource('documents')->multiple()->withoutControl(),
        ]);
    }
}
