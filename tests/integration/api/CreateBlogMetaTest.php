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
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;

/**
 * Only an approver may publish a pending article: creating meta again must not.
 */
class CreateBlogMetaTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    const OTHER_WRITER = 7; // writer who authored none of the discussions
    const WRITER = 3; // non-admin with blog.writeArticles only

    const OLD_DISCUSSION = 1;   // created long ago -> conversion, auto-approved
    const FRESH_DISCUSSION = 2; // created just now -> subject to review
    const PENDING_ARTICLE = 3;  // the writer's own article, awaiting review
    const FRESH_PUBLISHED_ARTICLE = 4; // approved within its first 30 seconds
    const APPROVER = 5; // non-admin writer who can also approve

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'fof-blog');

        $old = Carbon::parse('2025-01-01 00:00:00');
        $now = Carbon::now();

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
                ['id' => self::WRITER, 'username' => 'writer', 'email' => 'writer@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::OTHER_WRITER, 'username' => 'otherwriter', 'email' => 'otherwriter@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::APPROVER, 'username' => 'approver', 'email' => 'approver@machine.local', 'is_email_confirmed' => 1],
            ],
            'groups' => [
                ['id' => 100, 'name_singular' => 'Writer', 'name_plural' => 'Writers'],
                ['id' => 101, 'name_singular' => 'Approver', 'name_plural' => 'Approvers'],
            ],
            'group_user' => [
                ['user_id' => self::WRITER, 'group_id' => 100],
                ['user_id' => self::OTHER_WRITER, 'group_id' => 100],
                ['user_id' => self::APPROVER, 'group_id' => 101],
            ],
            'group_permission' => [
                ['group_id' => 100, 'permission' => 'blog.writeArticles'],
                ['group_id' => 101, 'permission' => 'blog.writeArticles'],
                ['group_id' => 101, 'permission' => 'blog.canApprovePosts'],
            ],
            'discussions' => [
                ['id' => self::OLD_DISCUSSION, 'title' => 'Old discussion', 'slug' => 'old-discussion', 'user_id' => self::WRITER, 'first_post_id' => 1, 'comment_count' => 1, 'created_at' => $old, 'last_posted_at' => $old, 'is_private' => 0],
                ['id' => self::FRESH_DISCUSSION, 'title' => 'Fresh discussion', 'slug' => 'fresh-discussion', 'user_id' => self::WRITER, 'first_post_id' => 2, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'is_private' => 0],
                ['id' => self::PENDING_ARTICLE, 'title' => 'Pending article', 'slug' => 'pending-article', 'user_id' => self::WRITER, 'first_post_id' => 3, 'comment_count' => 1, 'created_at' => $old, 'last_posted_at' => $old, 'is_private' => 0],
                ['id' => self::FRESH_PUBLISHED_ARTICLE, 'title' => 'Published article', 'slug' => 'published-article', 'user_id' => self::WRITER, 'first_post_id' => 4, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'is_private' => 0],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => self::OLD_DISCUSSION, 'number' => 1, 'user_id' => self::WRITER, 'type' => 'comment', 'content' => '<t><p>Old.</p></t>', 'created_at' => $old],
                ['id' => 2, 'discussion_id' => self::FRESH_DISCUSSION, 'number' => 1, 'user_id' => self::WRITER, 'type' => 'comment', 'content' => '<t><p>Fresh.</p></t>', 'created_at' => $now],
                ['id' => 3, 'discussion_id' => self::PENDING_ARTICLE, 'number' => 1, 'user_id' => self::WRITER, 'type' => 'comment', 'content' => '<t><p>Pending.</p></t>', 'created_at' => $old],
                ['id' => 4, 'discussion_id' => self::FRESH_PUBLISHED_ARTICLE, 'number' => 1, 'user_id' => self::WRITER, 'type' => 'comment', 'content' => '<t><p>Published.</p></t>', 'created_at' => $now],
            ],
            'blog_meta' => [
                ['id' => 1, 'discussion_id' => self::PENDING_ARTICLE, 'summary' => 'Pending summary.', 'is_featured' => 0, 'is_sized' => 0, 'is_pending_review' => 1],
                ['id' => 2, 'discussion_id' => self::FRESH_PUBLISHED_ARTICLE, 'summary' => 'Published summary.', 'is_featured' => 0, 'is_sized' => 0, 'is_pending_review' => 0],
            ],
        ]);

        $this->setting('blog_tags', '1');
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function postMeta(int $authenticatedAs, int $discussionId, array $attributes = []): \Psr\Http\Message\ResponseInterface
    {
        return $this->send(
            $this->request('POST', '/api/blogMeta', [
                'authenticatedAs' => $authenticatedAs,
                'json'            => [
                    'data' => [
                        'type'          => 'blogMeta',
                        'attributes'    => $attributes,
                        'relationships' => [
                            'discussion' => [
                                'data' => ['type' => 'discussions', 'id' => (string) $discussionId],
                            ],
                        ],
                    ],
                ],
            ])
        );
    }

    protected function isPendingReview(int $discussionId): int
    {
        return (int) $this->database()->table('blog_meta')->where('discussion_id', $discussionId)->value('is_pending_review');
    }

    /**
     * @test
     */
    public function converting_an_old_discussion_is_auto_approved_even_when_review_is_required(): void
    {
        $this->setting('blog_requires_review', '1');

        $response = $this->postMeta(self::WRITER, self::OLD_DISCUSSION);

        $this->assertEquals(201, $response->getStatusCode());
        $this->assertSame(0, $this->isPendingReview(self::OLD_DISCUSSION));
    }

    /**
     * @test
     */
    public function meta_for_a_fresh_discussion_is_pending_when_review_is_required(): void
    {
        $this->setting('blog_requires_review', '1');

        $this->postMeta(self::WRITER, self::FRESH_DISCUSSION);

        $this->assertSame(1, $this->isPendingReview(self::FRESH_DISCUSSION));
    }

    /**
     * @test
     */
    public function creating_meta_again_does_not_publish_a_pending_article(): void
    {
        $this->setting('blog_requires_review', '1');

        $response = $this->postMeta(self::WRITER, self::PENDING_ARTICLE, ['summary' => 'Resubmitted summary.']);

        $this->assertEquals(201, $response->getStatusCode());
        $this->assertSame(1, $this->isPendingReview(self::PENDING_ARTICLE));
        $this->assertSame('Resubmitted summary.', $this->database()->table('blog_meta')->where('discussion_id', self::PENDING_ARTICLE)->value('summary'));
        $this->assertEquals(1, $this->database()->table('blog_meta')->where('discussion_id', self::PENDING_ARTICLE)->count());

        $guest = $this->send($this->request('GET', '/api/discussions/'.self::PENDING_ARTICLE));

        $this->assertEquals(404, $guest->getStatusCode());
    }

    /**
     * @test
     */
    public function creating_meta_again_does_not_publish_a_pending_article_once_review_is_no_longer_required(): void
    {
        $response = $this->postMeta(self::WRITER, self::PENDING_ARTICLE);

        $this->assertEquals(201, $response->getStatusCode());
        $this->assertSame(1, $this->isPendingReview(self::PENDING_ARTICLE));
    }

    /**
     * @test
     */
    public function creating_meta_again_keeps_a_published_article_published(): void
    {
        $this->setting('blog_requires_review', '1');

        $response = $this->postMeta(self::WRITER, self::FRESH_PUBLISHED_ARTICLE);

        $this->assertEquals(201, $response->getStatusCode());
        $this->assertSame(0, $this->isPendingReview(self::FRESH_PUBLISHED_ARTICLE));
        $this->assertEquals(200, $this->send($this->request('GET', '/api/discussions/'.self::FRESH_PUBLISHED_ARTICLE))->getStatusCode());
    }

    protected function patchPendingReview(int $authenticatedAs, bool $isPendingReview): \Psr\Http\Message\ResponseInterface
    {
        return $this->send(
            $this->request('PATCH', '/api/blogMeta/1', [
                'authenticatedAs' => $authenticatedAs,
                'json'            => [
                    'data' => [
                        'type'       => 'blogMeta',
                        'id'         => '1',
                        'attributes' => ['isPendingReview' => $isPendingReview],
                    ],
                ],
            ])
        );
    }

    /**
     * @test
     */
    public function writer_cannot_publish_their_pending_article_by_updating_it(): void
    {
        $this->patchPendingReview(self::WRITER, false);

        $this->assertSame(1, $this->isPendingReview(self::PENDING_ARTICLE));
    }

    /**
     * @test
     */
    public function approver_publishes_a_pending_article_by_updating_it(): void
    {
        $response = $this->patchPendingReview(self::APPROVER, false);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertSame(0, $this->isPendingReview(self::PENDING_ARTICLE));
    }

    /**
     * @test
     */
    public function writer_cannot_create_or_replace_meta_on_another_authors_discussion(): void
    {
        $this->setting('blog_requires_review', '1');

        $before = $this->database()->table('blog_meta')->orderBy('id')->get()->toArray();

        foreach ([self::OLD_DISCUSSION, self::FRESH_DISCUSSION, self::FRESH_PUBLISHED_ARTICLE] as $discussionId) {
            foreach ([[], ['summary' => 'Hijacked.']] as $attributes) {
                $this->assertEquals(403, $this->postMeta(self::OTHER_WRITER, $discussionId, $attributes)->getStatusCode());
            }
        }

        $this->assertEquals(404, $this->postMeta(self::OTHER_WRITER, self::PENDING_ARTICLE, ['summary' => 'Hijacked.'])->getStatusCode());

        $this->assertEquals($before, $this->database()->table('blog_meta')->orderBy('id')->get()->toArray());
    }
}
