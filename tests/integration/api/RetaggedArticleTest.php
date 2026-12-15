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
use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use FoF\Blog\BlogMeta\BlogMeta;
use FoF\Blog\Event\BlogMetaCreated;

class RetaggedArticleTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    const AUTHOR = 3;
    const SKIPS_REVIEW = 5;
    const APPROVER = 4; // writer who can approve, but has no other moderation rights
    const MEMBER = 2; // cannot write articles

    const BLOG_TAG = 1;
    const GENERAL_TAG = 2;
    const OTHER_BLOG_TAG = 3;
    const OLD_ARTICLE = 1; // published, and the tag's latest until a newer one is
    const DISCUSSION = 2; // in the general tag, without meta

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'fof-blog');

        $old = Carbon::parse('2025-01-01 00:00:00');
        $now = Carbon::now()->subSeconds(15); // past the flood limit

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
                ['id' => self::AUTHOR, 'username' => 'author', 'email' => 'author@machine.local', 'is_email_confirmed' => 1, 'discussion_count' => 2],
                ['id' => self::APPROVER, 'username' => 'approver', 'email' => 'approver@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::SKIPS_REVIEW, 'username' => 'trusted', 'email' => 'trusted@machine.local', 'is_email_confirmed' => 1],
            ],
            'groups' => [
                ['id' => 100, 'name_singular' => 'Writer', 'name_plural' => 'Writers'],
                ['id' => 101, 'name_singular' => 'Approver', 'name_plural' => 'Approvers'],
                ['id' => 102, 'name_singular' => 'Trusted', 'name_plural' => 'Trusted'],
            ],
            'group_user' => [
                ['user_id' => self::AUTHOR, 'group_id' => 100],
                ['user_id' => self::APPROVER, 'group_id' => 101],
                ['user_id' => self::SKIPS_REVIEW, 'group_id' => 102],
            ],
            'group_permission' => [
                ['group_id' => 100, 'permission' => 'blog.writeArticles'],
                ['group_id' => 101, 'permission' => 'blog.writeArticles'],
                ['group_id' => 101, 'permission' => 'blog.canApprovePosts'],
                ['group_id' => 102, 'permission' => 'blog.writeArticles'],
                ['group_id' => 102, 'permission' => 'blog.autoApprovePosts'],
            ],
            'tags' => [
                ['id' => self::BLOG_TAG, 'name' => 'Blog', 'slug' => 'blog', 'position' => 0, 'is_restricted' => false, 'is_hidden' => false, 'discussion_count' => 1, 'last_posted_at' => $old, 'last_posted_discussion_id' => self::OLD_ARTICLE, 'last_posted_user_id' => self::AUTHOR],
                ['id' => self::GENERAL_TAG, 'name' => 'General', 'slug' => 'general', 'position' => 1, 'is_restricted' => false, 'is_hidden' => false, 'discussion_count' => 1, 'last_posted_at' => $now, 'last_posted_discussion_id' => self::DISCUSSION, 'last_posted_user_id' => self::AUTHOR],
                ['id' => self::OTHER_BLOG_TAG, 'name' => 'News', 'slug' => 'news', 'position' => 2, 'is_restricted' => false, 'is_hidden' => false, 'discussion_count' => 0],
            ],
            'discussions' => [
                ['id' => self::OLD_ARTICLE, 'title' => 'Old article', 'slug' => 'old-article', 'user_id' => self::AUTHOR, 'first_post_id' => 1, 'comment_count' => 1, 'created_at' => $old, 'last_posted_at' => $old, 'last_posted_user_id' => self::AUTHOR, 'is_private' => 0],
                ['id' => self::DISCUSSION, 'title' => 'Fresh discussion', 'slug' => 'fresh-discussion', 'user_id' => self::AUTHOR, 'first_post_id' => 2, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'last_posted_user_id' => self::AUTHOR, 'is_private' => 0],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => self::OLD_ARTICLE, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Old.</p></t>', 'created_at' => $old],
                ['id' => 2, 'discussion_id' => self::DISCUSSION, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Fresh.</p></t>', 'created_at' => $now],
                ['id' => 3, 'discussion_id' => self::DISCUSSION, 'number' => 2, 'user_id' => self::MEMBER, 'type' => 'comment', 'content' => '<t><p>A reply.</p></t>', 'created_at' => $now],
            ],
            'discussion_tag' => [
                ['discussion_id' => self::OLD_ARTICLE, 'tag_id' => self::BLOG_TAG],
                ['discussion_id' => self::DISCUSSION, 'tag_id' => self::GENERAL_TAG],
            ],
            'blog_meta' => [
                ['id' => 1, 'discussion_id' => self::OLD_ARTICLE, 'is_featured' => 0, 'is_sized' => 0, 'is_pending_review' => 0],
            ],
        ]);

        $this->setting('blog_tags', '1|3');
        $this->setting('allow_tag_change', '-1');
        $this->setting('blog_requires_review', '1');
    }

    /**
     * @param array<string, mixed>|null $data
     */
    protected function api(string $method, string $path, ?int $actorId, ?array $data = null): \Psr\Http\Message\ResponseInterface
    {
        $options = $actorId ? ['authenticatedAs' => $actorId] : [];

        if ($data) {
            $options['json'] = ['data' => $data];
        }

        $request = $this->request($method, $path, $options);

        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);

        return $this->send($request->withQueryParams($query));
    }

    protected function approve(int $discussionId): void
    {
        $id = $this->database()->table('blog_meta')->where('discussion_id', $discussionId)->value('id');

        $response = $this->api('PATCH', "/api/blogMeta/$id", self::APPROVER, ['type' => 'blogMeta', 'id' => (string) $id, 'attributes' => ['isPendingReview' => false]]);

        $this->assertEquals(200, $response->getStatusCode());
    }

    protected function assertPrivate(bool $expected, int $discussionId): void
    {
        $this->assertSame($expected, (bool) $this->database()->table('discussions')->where('id', $discussionId)->value('is_private'));
    }

    protected function assertTag(int $tagId, int $count, ?int $lastDiscussionId): void
    {
        $tag = $this->database()->table('tags')->where('id', $tagId)->first();

        $this->assertEquals($count, $tag->discussion_count);
        $this->assertEquals($lastDiscussionId, $tag->last_posted_discussion_id);
    }

    protected function assertAuthorDiscussionCount(int $expected): void
    {
        $this->assertEquals($expected, $this->database()->table('users')->where('id', self::AUTHOR)->value('discussion_count'));
    }

    /**
     * @param int|array<int|string> $tagIds
     * @param array<string, mixed>  $attributes
     */
    protected function moveTo($tagIds, int $actorId, int $discussionId = self::DISCUSSION, array $attributes = []): int
    {
        return $this->api('PATCH', "/api/discussions/$discussionId", $actorId, [
            'type'          => 'discussions',
            'id'            => (string) $discussionId,
            'attributes'    => $attributes,
            'relationships' => ['tags' => ['data' => array_map(fn ($id) => ['type' => 'tags', 'id' => (string) $id], (array) $tagIds)]],
        ])->getStatusCode();
    }

    protected function assertTagged(int $tagId, int $discussionId = self::DISCUSSION): void
    {
        $this->assertEquals([$tagId], $this->database()->table('discussion_tag')->where('discussion_id', $discussionId)->pluck('tag_id')->all());
    }

    /**
     * @test
     */
    public function a_discussion_moved_into_the_blog_is_reviewed_first(): void
    {
        $this->assertEquals(200, $this->moveTo(self::BLOG_TAG, self::AUTHOR));

        $this->assertTagged(self::BLOG_TAG);
        $this->assertPrivate(true, self::DISCUSSION);
        $this->assertTag(self::GENERAL_TAG, 0, null);
        $this->assertTag(self::BLOG_TAG, 1, self::OLD_ARTICLE);
        $this->assertAuthorDiscussionCount(1);
        $this->assertEquals(404, $this->api('GET', '/api/discussions/'.self::DISCUSSION, self::MEMBER)->getStatusCode());
        $this->assertEquals(200, $this->api('GET', '/api/discussions/'.self::DISCUSSION, self::AUTHOR)->getStatusCode());

        $this->assertStringNotContainsString('A reply.', (string) $this->api('GET', '/api/posts?filter[discussion]='.self::DISCUSSION, self::MEMBER)->getBody());

        $this->approve(self::DISCUSSION);
        $this->assertStringContainsString('A reply.', (string) $this->api('GET', '/api/posts?filter[discussion]='.self::DISCUSSION, self::MEMBER)->getBody());

        $this->assertPrivate(false, self::DISCUSSION);
        $this->assertTag(self::GENERAL_TAG, 0, null);
        $this->assertTag(self::BLOG_TAG, 2, self::DISCUSSION);
        $this->assertAuthorDiscussionCount(2);
    }

    /**
     * @test
     */
    public function meta_created_before_the_move_does_not_avoid_review(): void
    {
        $this->database()->table('blog_meta')->insert(['discussion_id' => self::DISCUSSION, 'summary' => 'My summary.', 'is_pending_review' => 0]);

        $this->assertEquals(200, $this->moveTo(self::BLOG_TAG, self::AUTHOR));

        $meta = $this->database()->table('blog_meta')->where('discussion_id', self::DISCUSSION)->get();

        $this->assertCount(1, $meta);
        $this->assertEquals(1, $meta[0]->is_pending_review);
        $this->assertEquals('My summary.', $meta[0]->summary);
        $this->assertPrivate(true, self::DISCUSSION);
    }

    /**
     * @test
     */
    public function moving_into_the_blog_requires_permission_to_write_articles(): void
    {
        $this->database()->table('discussions')->where('id', self::DISCUSSION)->update(['user_id' => self::MEMBER]);

        $this->assertEquals(403, $this->moveTo(self::BLOG_TAG, self::MEMBER));

        $this->assertTagged(self::GENERAL_TAG);
        $this->assertPrivate(false, self::DISCUSSION);

        $this->assertEquals(200, $this->moveTo(self::GENERAL_TAG, self::MEMBER));
    }

    /**
     * @test
     */
    public function users_who_skip_review_publish_by_moving(): void
    {
        $this->database()->table('discussions')->where('id', self::DISCUSSION)->update(['user_id' => self::SKIPS_REVIEW]);

        $this->assertEquals(200, $this->moveTo(self::BLOG_TAG, self::SKIPS_REVIEW));

        $this->assertPrivate(false, self::DISCUSSION);
        $this->assertTag(self::GENERAL_TAG, 0, null);
        $this->assertTag(self::BLOG_TAG, 2, self::DISCUSSION);
    }

    /**
     * @test
     */
    public function moving_publishes_at_once_when_no_review_is_required(): void
    {
        $this->setting('blog_requires_review', '0');

        $this->assertEquals(200, $this->moveTo(self::BLOG_TAG, self::AUTHOR));

        $this->assertPrivate(false, self::DISCUSSION);
        $this->assertTag(self::BLOG_TAG, 2, self::DISCUSSION);
    }

    /**
     * @test
     */
    public function a_published_article_moved_within_the_blog_stays_published(): void
    {
        $this->assertEquals(200, $this->moveTo(self::OTHER_BLOG_TAG, self::AUTHOR, self::OLD_ARTICLE));

        $this->assertTagged(self::OTHER_BLOG_TAG, self::OLD_ARTICLE);
        $this->assertPrivate(false, self::OLD_ARTICLE);
        $this->assertTag(self::OTHER_BLOG_TAG, 1, self::OLD_ARTICLE);
    }

    /**
     * @test
     */
    public function a_pending_article_moved_out_of_the_blog_stays_pending(): void
    {
        $this->moveTo(self::BLOG_TAG, self::AUTHOR);
        $this->assertEquals(200, $this->moveTo(self::GENERAL_TAG, self::AUTHOR));

        $this->assertPrivate(true, self::DISCUSSION);
        $this->assertTag(self::GENERAL_TAG, 0, null);

        $this->approve(self::DISCUSSION);

        $this->assertTag(self::GENERAL_TAG, 1, self::DISCUSSION);
        $this->assertTag(self::BLOG_TAG, 1, self::OLD_ARTICLE);
    }

    /**
     * @test
     */
    public function a_discussion_hidden_while_it_is_moved_leaves_its_old_tag(): void
    {
        $this->grantModerationToAuthor();

        $this->assertEquals(200, $this->moveTo(self::BLOG_TAG, self::AUTHOR, self::DISCUSSION, ['isHidden' => true]));

        $this->assertPrivate(true, self::DISCUSSION);
        $this->assertTag(self::GENERAL_TAG, 0, null);
    }

    /**
     * @test
     */
    public function a_discussion_restored_while_it_is_moved_was_not_in_its_old_tag(): void
    {
        $this->grantModerationToAuthor();
        $this->api('PATCH', '/api/discussions/'.self::DISCUSSION, self::AUTHOR, ['type' => 'discussions', 'id' => (string) self::DISCUSSION, 'attributes' => ['isHidden' => true]]);
        $this->assertTag(self::GENERAL_TAG, 0, null);

        $this->assertEquals(200, $this->moveTo(self::BLOG_TAG, self::AUTHOR, self::DISCUSSION, ['isHidden' => false]));

        $this->assertPrivate(true, self::DISCUSSION);
        $this->assertTag(self::GENERAL_TAG, 0, null);
    }

    protected function grantModerationToAuthor(): void
    {
        $this->database()->table('group_permission')->insert([
            ['group_id' => 100, 'permission' => 'discussion.hide'],
        ]);
    }

    /**
     * @test
     */
    public function a_move_that_cannot_be_made_pending_does_not_happen(): void
    {
        $this->app();

        BlogMeta::saving(function () {
            throw new \RuntimeException('Not saved');
        });

        $this->assertEquals(500, $this->moveTo(self::BLOG_TAG, self::AUTHOR));

        $this->assertTagged(self::GENERAL_TAG);
    }

    /**
     * @test
     */
    public function an_unknown_tag_does_not_avoid_review(): void
    {
        $this->moveTo([self::BLOG_TAG, 9999], self::AUTHOR);

        $this->assertPrivate(true, self::DISCUSSION);
    }

    /**
     * @test
     */
    public function a_refused_article_is_not_left_in_the_blog(): void
    {
        $this->assertEquals(403, $this->create([self::BLOG_TAG], self::MEMBER));
        $this->assertNothingCreatedInTheBlog();
        $this->assertFalse($this->database()->table('discussions')->where('title', 'Refused article')->exists());
    }

    /**
     * @test
     */
    public function an_article_that_could_not_be_created_is_not_left_in_the_blog(): void
    {
        $this->assertEquals(500, $this->create([self::BLOG_TAG, 9999], self::AUTHOR));
        $this->assertNothingCreatedInTheBlog();
    }

    /**
     * @param int[] $tagIds
     */
    protected function create(array $tagIds, int $actorId): int
    {
        return $this->api('POST', '/api/discussions', $actorId, [
            'type'          => 'discussions',
            'attributes'    => ['title' => 'Refused article', 'content' => 'Long enough to pass validation.'],
            'relationships' => ['tags' => ['data' => array_map(fn ($id) => ['type' => 'tags', 'id' => (string) $id], $tagIds)]],
        ])->getStatusCode();
    }

    protected function assertNothingCreatedInTheBlog(): void
    {
        $this->assertEquals([self::OLD_ARTICLE], $this->database()->table('discussion_tag')->where('tag_id', self::BLOG_TAG)->pluck('discussion_id')->all());
    }

    /**
     * @test
     */
    public function moving_into_the_blog_requires_permission_even_without_review(): void
    {
        $this->setting('blog_requires_review', '0');
        $this->database()->table('discussions')->where('id', self::DISCUSSION)->update(['user_id' => self::MEMBER]);

        $this->assertEquals(403, $this->moveTo(self::BLOG_TAG, self::MEMBER));
        $this->assertTagged(self::GENERAL_TAG);
    }

    /**
     * @test
     */
    public function the_permissions_of_the_user_who_moves_it_decide(): void
    {
        $this->database()->table('group_permission')->insert([
            ['group_id' => 100, 'permission' => 'discussion.tag'],
        ]);
        $this->database()->table('discussions')->where('id', self::DISCUSSION)->update(['user_id' => self::SKIPS_REVIEW]);

        $this->assertEquals(200, $this->moveTo(self::BLOG_TAG, self::AUTHOR));
        $this->assertPrivate(true, self::DISCUSSION);

        foreach ([self::AUTHOR => 404, self::SKIPS_REVIEW => 200, self::APPROVER => 200] as $actorId => $status) {
            $this->assertEquals($status, $this->api('GET', '/api/discussions/'.self::DISCUSSION, $actorId)->getStatusCode());
        }
    }

    /**
     * @test
     */
    public function a_tag_count_that_is_already_too_low_does_not_stop_the_move(): void
    {
        $this->database()->table('tags')->where('id', self::GENERAL_TAG)->update(['discussion_count' => 0]);

        $this->assertEquals(200, $this->moveTo(self::BLOG_TAG, self::AUTHOR));

        $this->assertTagged(self::BLOG_TAG);
        $this->assertTag(self::GENERAL_TAG, 0, null);
    }

    /**
     * @test
     */
    public function the_article_is_announced_once_it_is_in_the_blog(): void
    {
        $tags = null;

        $this->extend(
            (new Extend\Event())->listen(BlogMetaCreated::class, function (BlogMetaCreated $event) use (&$tags) {
                $tags = $event->blogMeta->discussion->tags->pluck('id')->all();
            })
        );

        $this->moveTo(self::BLOG_TAG, self::AUTHOR);

        $this->assertEquals([self::BLOG_TAG], $tags);
    }
}
