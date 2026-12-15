<?php

/*
 * This file is part of fof/blog.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Blog\Listeners;

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Saving;
use Flarum\Foundation\DispatchEventsTrait;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use FoF\Blog\BlogMeta\BlogMeta;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;

class ReviewDiscussionMovedToBlog
{
    use DispatchEventsTrait;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        Dispatcher $events
    ) {
        $this->events = $events;
    }

    public function handle(Saving $event): void
    {
        $discussion = $event->discussion;
        $linkage = $event->data['relationships']['tags']['data'] ?? null;

        if (!$discussion->exists || !is_array($linkage)) {
            return;
        }

        $actor = $event->actor;
        $newTagIds = array_map(fn ($tag) => (int) ($tag['id'] ?? 0), $linkage);

        $blogTags = array_filter(explode('|', (string) $this->settings->get('blog_tags', '')), 'is_numeric');

        if (!array_intersect($newTagIds, $blogTags)) {
            return;
        }

        $oldTags = $discussion->tags()->get();

        if ($oldTags->whereIn('id', $blogTags)->isNotEmpty()) {
            return;
        }

        $actor->assertCan('blog.writeArticles');

        if (!$this->settings->get('blog_requires_review', false) || $actor->can('blog.autoApprovePosts')) {
            return;
        }

        // Before the new tags are saved, which flarum/tags already arranged: if this
        // fails, the discussion isn't in the blog.
        $callbacks = $discussion->releaseAfterSaveCallbacks();
        $blogMeta = null;

        $discussion->afterSave(function (Discussion $discussion) use ($oldTags, &$blogMeta) {
            $blogMeta = $this->markAsPending($discussion, $oldTags);
        });

        foreach ($callbacks as $callback) {
            $discussion->afterSave($callback);
        }

        $discussion->afterSave(function () use ($actor, &$blogMeta) {
            $this->dispatchEventsFor($blogMeta, $actor);
        });
    }

    private function markAsPending(Discussion $discussion, Collection $oldTags): BlogMeta
    {
        // Existing meta may never have been reviewed: writers can add it to any discussion of theirs.
        $blogMeta = BlogMeta::where('discussion_id', $discussion->id)->first()
            ?? BlogMeta::build($discussion->id, null, null, false, false, true);

        $blogMeta->is_pending_review = true;

        // Hidden or restored by the same request: flarum/tags won't count that, as the discussion will be private.
        if ($discussion->wasChanged('hidden_at') && !$discussion->is_private) {
            foreach ($oldTags as $tag) {
                BlogMeta::changeTagCount($tag, $discussion->hidden_at ? -1 : 1);
            }
        }

        $blogMeta->setRelation('discussion', $discussion->setRelation('tags', $oldTags));
        $blogMeta->save();

        $discussion->unsetRelation('blogMeta');

        return $blogMeta;
    }
}
