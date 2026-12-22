<?php

/*
 * This file is part of fof/blog.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace FoF\Blog\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Blog\BlogMeta;
use PHPUnit\Framework\Attributes\Test;

class BlogMetaVisibilityTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    const ADMIN = 1;
    const MEMBER = 2;
    const AUTHOR = 3;
    const APPROVER = 4;

    const PUBLISHED_META = 11;
    const PENDING_META = 12;
    const RESTRICTED_META = 13;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'fof-blog');

        $now = Carbon::parse('2025-01-01 00:00:00');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => self::AUTHOR, 'username' => 'author', 'email' => 'author@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::APPROVER, 'username' => 'approver', 'email' => 'approver@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 100, 'name_singular' => 'Approver', 'name_plural' => 'Approvers'],
            ],
            'group_user' => [
                ['user_id' => self::APPROVER, 'group_id' => 100],
            ],
            'group_permission' => [
                ['group_id' => 100, 'permission' => 'blog.canApprovePosts'],
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'Blog', 'slug' => 'blog', 'position' => 0, 'is_restricted' => false],
                ['id' => 2, 'name' => 'Staff', 'slug' => 'staff', 'position' => 1, 'is_restricted' => true],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Published', 'slug' => 'published', 'user_id' => self::AUTHOR, 'first_post_id' => 1, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'is_private' => 0],
                ['id' => 2, 'title' => 'Pending', 'slug' => 'pending', 'user_id' => self::AUTHOR, 'first_post_id' => 2, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'is_private' => 1],
                ['id' => 3, 'title' => 'Restricted', 'slug' => 'restricted', 'user_id' => self::ADMIN, 'first_post_id' => 3, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'is_private' => 0],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Published.</p></t>', 'created_at' => $now],
                ['id' => 2, 'discussion_id' => 2, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Pending.</p></t>', 'created_at' => $now],
                ['id' => 3, 'discussion_id' => 3, 'number' => 1, 'user_id' => self::ADMIN, 'type' => 'comment', 'content' => '<t><p>Restricted.</p></t>', 'created_at' => $now],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
                ['discussion_id' => 2, 'tag_id' => 1],
                ['discussion_id' => 3, 'tag_id' => 2],
            ],
            'blog_meta' => [
                ['id' => self::PUBLISHED_META, 'discussion_id' => 1, 'is_pending_review' => 0],
                ['id' => self::PENDING_META, 'discussion_id' => 2, 'is_pending_review' => 1],
                ['id' => self::RESTRICTED_META, 'discussion_id' => 3, 'is_pending_review' => 0],
            ],
        ]);

        $this->setting('blog_tags', '1|2');
    }

    /**
     * @return int[]
     */
    protected function visibleMetaIds(User $actor): array
    {
        return BlogMeta::whereVisibleTo($actor)->orderBy('id')->pluck('id')->all();
    }

    #[Test]
    public function blog_meta_is_visible_to_whoever_can_see_the_article(): void
    {
        $this->app();

        $this->assertSame([self::PUBLISHED_META], $this->visibleMetaIds(new Guest()), 'guest');
        $this->assertSame([self::PUBLISHED_META], $this->visibleMetaIds(User::find(self::MEMBER)), 'member');
        $this->assertSame([self::PUBLISHED_META, self::PENDING_META], $this->visibleMetaIds(User::find(self::AUTHOR)), 'author');
        $this->assertSame([self::PUBLISHED_META, self::PENDING_META], $this->visibleMetaIds(User::find(self::APPROVER)), 'approver');
        $this->assertSame([self::PUBLISHED_META, self::PENDING_META, self::RESTRICTED_META], $this->visibleMetaIds(User::find(self::ADMIN)), 'admin');
    }

    #[Test]
    public function discussion_lists_include_blog_meta_without_checking_its_visibility_again(): void
    {
        $checks = 0;

        $this->extend(
            (new Extend\ModelVisibility(BlogMeta::class))
                ->scope(function () use (&$checks) {
                    $checks++;
                })
        );

        $response = $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => self::MEMBER])
                ->withQueryParams(['include' => 'blogMeta'])
        );

        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([(string) self::PUBLISHED_META], array_column($body['included'] ?? [], 'id'));
        $this->assertSame(0, $checks);
    }
}
