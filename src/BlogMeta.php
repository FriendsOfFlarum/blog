<?php

/*
 * This file is part of fof/blog.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Blog;

use Flarum\Database\AbstractModel;
use Flarum\Database\ScopeVisibilityTrait;
use Flarum\Discussion\Discussion;
use Flarum\Foundation\EventGeneratorTrait;
use Flarum\Tags\Tag;
use FoF\Blog\Event\ArticleApproved;
use FoF\Blog\Event\ArticleFeatured;
use FoF\Blog\Event\ArticleUnfeatured;
use FoF\Blog\Event\BlogMetaCreated;
use FoF\Blog\Event\BlogMetaUpdated;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;

/**
 * @property int             $id
 * @property int             $discussion_id
 * @property string|null     $featured_image
 * @property string|null     $summary
 * @property bool|null       $is_featured
 * @property bool|null       $is_sized
 * @property bool|null       $is_pending_review
 * @property Discussion|null $discussion
 */
class BlogMeta extends AbstractModel
{
    use EventGeneratorTrait;
    use ScopeVisibilityTrait;

    protected $table = 'blog_meta';

    protected $casts = [
        'is_featured'       => 'bool',
        'is_sized'          => 'bool',
        'is_pending_review' => 'bool',
    ];

    public static function build(int $discussionId, ?string $featuredImage, ?string $summary, ?bool $isFeatured, ?bool $isSized, bool $isPendingReview): static
    {
        $blogMeta = new static();
        $blogMeta->discussion_id = $discussionId;
        $blogMeta->featured_image = $featuredImage;
        $blogMeta->summary = $summary;
        $blogMeta->is_featured = $isFeatured;
        $blogMeta->is_sized = $isSized;
        $blogMeta->is_pending_review = $isPendingReview;

        return $blogMeta;
    }

    public static function boot()
    {
        parent::boot();

        static::created(function (self $blogMeta) {
            $blogMeta->raise(new BlogMetaCreated($blogMeta));
        });

        static::updated(function (self $blogMeta) {
            // Publishing a pending article is its own domain event...
            if ($blogMeta->wasChanged('is_pending_review') && !$blogMeta->is_pending_review) {
                $blogMeta->raise(new ArticleApproved($blogMeta));
            }

            // ...as is (un)featuring an article...
            if ($blogMeta->wasChanged('is_featured')) {
                $blogMeta->raise($blogMeta->is_featured ? new ArticleFeatured($blogMeta) : new ArticleUnfeatured($blogMeta));
            }

            // ...while any other change is a meta content update.
            $changed = array_keys(Arr::except($blogMeta->getChanges(), ['is_pending_review', 'is_featured']));

            if ($changed !== []) {
                $blogMeta->raise(new BlogMetaUpdated($blogMeta, $changed));
            }
        });
    }

    public function save(array $options = [])
    {
        $privacyChanged = false;

        // An article approved without its discussion becoming public would be out of everyone's reach.
        $saved = $this->getConnection()->transaction(function () use ($options, &$privacyChanged) {
            $saved = parent::save($options);

            if ($saved && ($this->is_pending_review || $this->wasChanged('is_pending_review'))) {
                $privacyChanged = $this->updateDiscussionPrivacy();
            }

            return $saved;
        });

        // Outside the transaction: on MariaDB, approving two articles in the same tag at once would fail.
        if ($privacyChanged) {
            $this->updateDiscussionCounts();
        }

        return $saved;
    }

    /**
     * Saving the discussion lets every extension's privacy check run again.
     */
    private function updateDiscussionPrivacy(): bool
    {
        $discussion = $this->discussion;

        if (!$discussion) {
            return false;
        }

        // A discussion being created is counted once it has its first post.
        if ($discussion->wasRecentlyCreated) {
            $discussion->save();

            return false;
        }

        // Locked and read again: another approval may have changed it since it was loaded.
        $current = Discussion::query()->lockForUpdate()->find($discussion->id);

        if (!$current) {
            return false;
        }

        $discussion->setRawAttributes($current->getAttributes(), true);

        $wasPrivate = (bool) $discussion->is_private;
        $discussion->save();

        return (bool) $discussion->is_private !== $wasPrivate;
    }

    /**
     * Never below zero: the column is unsigned, so MySQL would refuse if the count was already too low.
     *
     * @internal
     */
    public static function changeTagCount(Tag $tag, int $delta): void
    {
        Tag::query()
            ->whereKey($tag->id)
            ->when($delta < 0, fn ($query) => $query->where('discussion_count', '>', 0))
            ->increment('discussion_count', $delta);
    }

    /**
     * A change of privacy fires no event that would update these.
     */
    private function updateDiscussionCounts(): void
    {
        $discussion = $this->discussion;

        foreach ($discussion->tags as $tag) {
            if ($discussion->hidden_at === null) {
                static::changeTagCount($tag, $discussion->is_private ? -1 : 1);
            }

            if (!$discussion->is_private || $tag->last_posted_discussion_id == $discussion->id) {
                $tag->refreshLastPostedDiscussion()->save();
            }
        }

        if ($discussion->user) {
            $discussion->user->refreshDiscussionCount()->save();
        }
    }

    public function discussion(): BelongsTo
    {
        return $this->belongsTo(Discussion::class);
    }
}
