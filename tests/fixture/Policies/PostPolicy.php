<?php

namespace TestApp\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use TestApp\Models\Post;

class PostPolicy
{
    /**
     * Abilities denied by the current test.
     *
     * @var list<string>
     */
    public static array $denied = [];

    /**
     * Whether `view()` refuses the featured posts: it reads a column that a light read may not
     * select.
     */
    public static bool $hidesFeatured = false;

    /**
     * The same, with `?? false`, which Eloquent doesn't report for a column that wasn't loaded.
     */
    public static bool $hidesFeaturedLoosely = false;

    public function viewAny(Authenticatable $user): bool
    {
        return ! in_array('viewAny', self::$denied, true);
    }

    public function create(Authenticatable $user): bool
    {
        return ! in_array('create', self::$denied, true);
    }

    public function view(Authenticatable $user, Post $post): bool
    {
        if (self::$hidesFeatured && $post->featured) {
            return false;
        }
        if (self::$hidesFeaturedLoosely && ($post->featured ?? false)) {
            return false;
        }

        return ! in_array('view', self::$denied, true);
    }

    public function update(Authenticatable $user, Post $post): bool
    {
        return ! in_array('update', self::$denied, true) && $post->title !== 'Locked';
    }

    public function delete(Authenticatable $user, Post $post): bool
    {
        return ! in_array('delete', self::$denied, true) && $post->title !== 'Locked';
    }

    public function publishPosts(Authenticatable $user, Post $post): bool
    {
        return ! in_array('publishPosts', self::$denied, true) && $post->status !== 'archived';
    }

    /**
     * The statistics of a post, as the ability of a widget of its page: not for drafts.
     */
    public function viewStats(Authenticatable $user, Post $post): bool
    {
        return $post->status !== 'draft';
    }
}
