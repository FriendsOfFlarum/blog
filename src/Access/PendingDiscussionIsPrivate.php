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

use Flarum\Discussion\Discussion;
use FoF\Blog\BlogMeta\BlogMeta;

class PendingDiscussionIsPrivate
{
    public function __invoke(Discussion $discussion): bool
    {
        return $discussion->exists && BlogMeta::where('discussion_id', $discussion->id)->where('is_pending_review', true)->exists();
    }
}
