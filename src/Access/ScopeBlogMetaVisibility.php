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

class ScopeBlogMetaVisibility
{
    public function __invoke(User $actor, Builder $query): void
    {
        $query->whereHas('discussion', fn (Builder $query) => $query->whereVisibleTo($actor));
    }
}
