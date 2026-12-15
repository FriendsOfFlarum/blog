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

use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;
use FoF\Blog\BlogMeta\BlogMeta;

class BlogMetaPolicy extends AbstractPolicy
{
    public function edit(User $actor, BlogMeta $blogMeta): ?string
    {
        if (!$actor->exists || !$actor->hasPermission('blog.writeArticles')) {
            return null;
        }

        $discussion = $blogMeta->discussion;

        if (
            $discussion->user_id == $actor->id
            || $actor->can('rename', $discussion)
            || $actor->can('editPosts', $discussion)
        ) {
            return $this->allow();
        }

        return null;
    }
}
