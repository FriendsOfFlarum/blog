<?php

/*
 * This file is part of fof/blog.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Blog\Access;

use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

class ScopePrivateDiscussionVisibility
{
    public function __invoke(User $actor, Builder $query): void
    {
        $canApprove = $actor->hasPermission('blog.canApprovePosts');

        if (!$canApprove && !$actor->exists) {
            return;
        }

        // Always `orWhere`: each `viewPrivate` scope adds to what the others allow.
        $query->orWhere(function (Builder $query) use ($actor, $canApprove) {
            $query->whereIn('discussions.id', function ($query) {
                $query->select('discussion_id')->from('blog_meta')->where('is_pending_review', 1);
            });

            if (!$canApprove) {
                $query->where('discussions.user_id', $actor->id);
            }
        });
    }
}
