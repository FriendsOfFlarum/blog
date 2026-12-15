<?php

/*
 * This file is part of fof/blog.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

use Carbon\Carbon;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema) {
        $db = $schema->getConnection();

        // Including those already private, in case an earlier run was interrupted.
        $pending = $db->table('discussions')
            ->join('blog_meta', 'blog_meta.discussion_id', '=', 'discussions.id')
            ->where('blog_meta.is_pending_review', 1)
            ->distinct()
            ->pluck('discussions.user_id', 'discussions.id');

        $tagIds = [];

        foreach ($pending->keys()->chunk(500) as $ids) {
            $tagIds[] = $db->table('discussion_tag')->whereIn('discussion_id', $ids->all())->distinct()->pluck('tag_id')->all();

            $db->table('discussions')->whereIn('id', $ids->all())->update(['is_private' => 1]);
        }

        foreach (array_unique(array_merge([], ...$tagIds)) as $tagId) {
            $counted = $db->table('discussions')
                ->join('discussion_tag', 'discussion_tag.discussion_id', '=', 'discussions.id')
                ->where('discussion_tag.tag_id', $tagId)
                ->where('discussions.is_private', 0)
                ->whereNull('discussions.hidden_at');

            $last = (clone $counted)
                ->orderByDesc('discussions.last_posted_at')
                ->first(['discussions.id', 'discussions.last_posted_at', 'discussions.last_posted_user_id']);

            $db->table('tags')->where('id', $tagId)->update([
                'discussion_count'          => $counted->count(),
                'last_posted_at'            => $last ? $last->last_posted_at : null,
                'last_posted_discussion_id' => $last ? $last->id : null,
                'last_posted_user_id'       => $last ? $last->last_posted_user_id : null,
            ]);
        }

        foreach ($pending->filter()->unique() as $userId) {
            $db->table('users')->where('id', $userId)->update([
                'discussion_count' => $db->table('discussions')->where('user_id', $userId)->where('is_private', 0)->count(),
            ]);
        }
    },
    'down' => function (Builder $schema) {
        // Uninstalling drops the review state, without which nobody could reach these
        // discussions. Hide them instead, so that moderators can restore or delete them.
        $db = $schema->getConnection();

        $pending = $db->table('discussions')
            ->join('blog_meta', 'blog_meta.discussion_id', '=', 'discussions.id')
            ->where('blog_meta.is_pending_review', 1)
            ->distinct()
            ->pluck('discussions.user_id', 'discussions.id');

        foreach ($pending->keys()->chunk(500) as $ids) {
            $db->table('discussions')->whereIn('id', $ids->all())->whereNull('hidden_at')->update(['hidden_at' => Carbon::now()]);
            $db->table('discussions')->whereIn('id', $ids->all())->update(['is_private' => 0]);
        }

        foreach ($pending->filter()->unique() as $userId) {
            $db->table('users')->where('id', $userId)->update([
                'discussion_count' => $db->table('discussions')->where('user_id', $userId)->where('is_private', 0)->count(),
            ]);
        }
    },
];
