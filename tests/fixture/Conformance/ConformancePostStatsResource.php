<?php

namespace TestApp\Conformance;

use Panneau\Dashboard\Widget;
use Panneau\Dashboard\WidgetRequest;
use Panneau\Resources\Open;
use Panneau\Resources\ResourceShow;
use TestApp\Models\Post;
use TestApp\Panneau\Resources\PostsResource;
use TestApp\Repositories\HeaderPostsRepository;

/**
 * The posts again, as a panel of statistics: each one opens its own page, with widgets, a period
 * and no fields (panneau-js decision 0123). The kit asks for the data of its widgets for some of
 * its items, and for their header, which the repository reads lightly.
 */
class ConformancePostStatsResource extends PostsResource
{
    public function id(): string
    {
        return 'post-stats';
    }

    public function singularLabel(): string
    {
        return 'Post statistics';
    }

    public function pluralLabel(): string
    {
        return 'Posts statistics';
    }

    public function repository(): string
    {
        return HeaderPostsRepository::class;
    }

    public function open(): string|Open
    {
        return 'show';
    }

    public function show(ResourceShow $show): ResourceShow
    {
        return $show
            ->widgets([
                Widget::stat('title-length')->label('Title length')->using(fn (WidgetRequest $request): array => [
                    'value' => $request->item instanceof Post ? mb_strlen((string) $request->item->title) : 0,
                    'help' => $request->period->option ?? 'All time',
                ]),
                Widget::series('views')->label('Views')->cache(60)->using(fn (WidgetRequest $request): array => [
                    'period' => 'day',
                    'points' => [['date' => $request->period->from ?? '2026-12-04', 'value' => (int) $request->itemId]],
                ]),
                Widget::breakdown('sources')->label('Sources')->period(false)->using(fn (): array => [
                    'items' => [['label' => 'Search', 'value' => 3], ['label' => 'Social', 'value' => 1]],
                    'total' => 4,
                ]),
                // Drawn from the list of the posts, as on any page
                Widget::stat('published')->label('Published')->resource(ConformancePostsResource::class, ['filter[status]' => 'published']),
            ])
            ->period(['7d', '30d', '90d', 'year'], '30d')
            ->fields(false);
    }
}
