<?php

/*
 * This file is part of fof/blog.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Blog\Api\Resource;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Database\IntegerKey;
use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Exception\PermissionDeniedException;
use FoF\Blog\BlogMeta;
use FoF\Blog\BlogMetaValidator;
use FoF\Blog\Event\BlogMetaSaving;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Tobyz\JsonApiServer\Context as OriginalContext;

/**
 * @extends Resource\AbstractDatabaseResource<BlogMeta>
 */
class BlogMetaResource extends Resource\AbstractDatabaseResource
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected BlogMetaValidator $validator
    ) {
    }

    public function type(): string
    {
        return 'blogMeta';
    }

    public function model(): string
    {
        return BlogMeta::class;
    }

    public function scope(Builder $query, OriginalContext $context): void
    {
        $query->whereVisibleTo($context->getActor());
    }

    public function find(string $id, OriginalContext $context): ?object
    {
        $meta = parent::find($id, $context);

        // Checked here rather than in `scope()`, which also runs for every
        // discussion list that includes its articles' meta.
        if ($meta && !$meta->discussion()->whereVisibleTo($context->getActor())->exists()) {
            return null;
        }

        return $meta;
    }

    public function newModel(OriginalContext $context): object
    {
        // A discussion only ever has one meta record: "creating" meta for a
        // discussion that already has one updates the existing record instead.
        // Not `Arr::get()`: it would prefer a literal dotted key, which the
        // relationship itself is not read from.
        $discussionId = $context->creating(self::class)
            ? $context->body()['data']['relationships']['discussion']['data']['id'] ?? null
            : null;

        $discussion = (is_string($discussionId) || is_int($discussionId)) && IntegerKey::fits(new Discussion(), (string) $discussionId)
            ? Discussion::whereVisibleTo($context->getActor())->find((int) $discussionId)
            : null;

        if (!$discussion) {
            return parent::newModel($context);
        }

        BlogMeta::unguard();

        return BlogMeta::firstOrNew(['discussion_id' => $discussion->id])->setRelation('discussion', $discussion);
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make()
                ->authenticated()
                ->can('blog.writeArticles')
                ->defaultInclude(['discussion']),
            Endpoint\Update::make()
                ->authenticated()
                ->can('update')
                ->defaultInclude(['discussion']),
        ];
    }

    public function fields(): array
    {
        $canEdit = fn (BlogMeta $meta, Context $context) => $context->getActor()->can('edit', $meta);

        return [
            Schema\Str::make('featuredImage')
                ->nullable()
                ->writable($canEdit),
            Schema\Str::make('summary')
                ->nullable()
                ->writable($canEdit),
            Schema\Boolean::make('isFeatured')
                ->writable($canEdit),
            Schema\Boolean::make('isSized')
                ->writable($canEdit),
            Schema\Boolean::make('isPendingReview')
                // The field stays writable so clients may always send it, but
                // the value only takes effect when an approver publishes a
                // pending article — anything else is silently ignored, as in
                // 1.x. New meta gets the flag in `creating()`.
                ->writable()
                ->set(function (BlogMeta $meta, ?bool $value, Context $context) {
                    if (
                        $context->updating()
                        && $meta->is_pending_review
                        && $context->getActor()->can('approve', $meta)
                    ) {
                        $meta->is_pending_review = (bool) $value;
                    }
                }),

            Schema\Relationship\ToOne::make('discussion')
                ->type('discussions')
                ->includable()
                ->requiredOnCreate()
                ->writableOnCreate(),
        ];
    }

    /**
     * @param BlogMeta $model
     */
    public function creating(object $model, OriginalContext $context): ?object
    {
        $context->getActor()->assertCan('edit', $model);

        // The record was looked up before the relationship was resolved: never
        // move one to another discussion, or add a second to the same one.
        if (BlogMeta::where('discussion_id', $model->discussion_id)->value('id') !== $model->id) {
            throw new PermissionDeniedException();
        }

        // Only an approver may publish a pending article, through the update endpoint.
        if ($model->exists) {
            return $model;
        }

        // Auto approve if the article already existed or it does not require a review.
        if ($model->discussion->created_at->diffInSeconds(Carbon::now(), true) > 30 || !$this->settings->get('blog_requires_review')) {
            $model->is_pending_review = false;
        } else {
            $model->is_pending_review = !$context->getActor()->can('blog.autoApprovePosts');
        }

        return $model;
    }

    /**
     * @param BlogMeta $model
     */
    public function saving(object $model, OriginalContext $context): ?object
    {
        // Allow extensions to add their own attributes.
        $this->events->dispatch(
            new BlogMetaSaving($model, $context->getActor(), Arr::get($context->body(), 'data', []))
        );

        $this->validator->assertValid($model->getDirty());

        return $model;
    }
}
