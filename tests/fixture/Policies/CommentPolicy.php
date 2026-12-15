<?php

namespace TestApp\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use TestApp\Models\Comment;

/**
 * Every comment can be read, written and deleted, except one whose body is "Locked".
 */
class CommentPolicy
{
    public function viewAny(?Authenticatable $user): bool
    {
        return true;
    }

    public function view(?Authenticatable $user, Comment $comment): bool
    {
        return true;
    }

    public function create(?Authenticatable $user): bool
    {
        return true;
    }

    public function update(?Authenticatable $user, Comment $comment): bool
    {
        return true;
    }

    public function delete(?Authenticatable $user, Comment $comment): bool
    {
        return $comment->body !== 'Locked';
    }

    public function restore(?Authenticatable $user, Comment $comment): bool
    {
        return true;
    }
}
