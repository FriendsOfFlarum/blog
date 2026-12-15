<?php

/*
 * This file is part of fof/blog.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Blog\Api;

use Flarum\Api\Context;
use Flarum\Api\Schema\Relationship\ToMany;
use Flarum\Discussion\Discussion;
use Flarum\Foundation\DispatchEventsTrait;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Tag;
use Flarum\User\User;
use FoF\Blog\BlogMeta;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;

/**
 * Extends the discussion's `tags` field rather than listening for `Saving`: the
 * request may name a tag by its ID or its slug, and only the field has the tags
 * these were resolved to.
 */
class ReviewDiscussionMovedToBlog
{
    use DispatchEventsTrait;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected Dispatcher $events
    ) {
    }

    public function __invoke(ToMany $field): ToMany
    {
        $original = clone $field;

        return $field->set(function (Discussion $discussion, array $tags, Context $context) use ($original) {
            $actor = $context->getActor();
            $blogMeta = null;

            // Before the new tags are saved: if this fails, the discussion isn't in the blog.
            if ($discussion->exists && $this->needsReview($discussion, array_map(fn (Tag $tag) => $tag->id, $tags), $actor)) {
                $oldTags = $discussion->tags()->get();

                $discussion->afterSave(function (Discussion $discussion) use ($oldTags, &$blogMeta) {
                    $blogMeta = $this->markAsPending($discussion, $oldTags);
                });
            }

            $original->setValue($discussion, $tags, $context);

            $discussion->afterSave(function () use ($actor, &$blogMeta) {
                if ($blogMeta) {
                    $this->dispatchEventsFor($blogMeta, $actor);
                }
            });
        });
    }

    /**
     * @param int[] $newTagIds
     */
    private function needsReview(Discussion $discussion, array $newTagIds, User $actor): bool
    {
        $blogTags = array_filter(explode('|', (string) $this->settings->get('blog_tags', '')), 'is_numeric');

        if (!array_intersect($newTagIds, $blogTags) || $discussion->tags()->whereIn('tags.id', $blogTags)->exists()) {
            return false;
        }

        $actor->assertCan('blog.writeArticles');

        return $this->settings->get('blog_requires_review', false) && !$actor->can('blog.autoApprovePosts');
    }

    /**
     * @param Collection<int, Tag> $oldTags
     */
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
