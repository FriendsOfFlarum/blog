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
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * Characterizes `POST /api/blogMeta` (the settings-modal path): writers may
 * attach meta to an existing discussion they authored or can edit, a discussion only ever gets one meta
 * record (creating again updates it), and the review flag of new meta is
 * computed server-side — articles older than 30 seconds are treated as
 * conversions of existing discussions and auto-approved even when review is
 * required. Meta that already exists keeps its review state.
 */
class CreateBlogMetaTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    const OTHER_WRITER = 7; // writer who authored none of the discussions
    const WRITER = 3; // non-admin with blog.writeArticles only

    const OLD_DISCUSSION = 1;   // created long ago -> conversion, auto-approved
    const FRESH_DISCUSSION = 2; // created just now -> subject to review
    const DISCUSSION_WITH_META = 3;
    const RESTRICTED_DISCUSSION = 4; // in a restricted tag the writer cannot see
    const PENDING_ARTICLE = 5; // the writer's own article, awaiting review
    const FRESH_PUBLISHED_ARTICLE = 6; // approved within its first 30 seconds

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'fof-blog');

        $old = Carbon::parse('2025-01-01 00:00:00');
        $now = Carbon::now();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => self::WRITER, 'username' => 'writer', 'email' => 'writer@machine.local', 'is_email_confirmed' => 1],
                ['id' => self::OTHER_WRITER, 'username' => 'otherwriter', 'email' => 'otherwriter@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 100, 'name_singular' => 'Writer', 'name_plural' => 'Writers'],
            ],
            'group_user' => [
                ['user_id' => self::WRITER, 'group_id' => 100],
                ['user_id' => self::OTHER_WRITER, 'group_id' => 100],
            ],
            'group_permission' => [
                ['group_id' => 100, 'permission' => 'blog.writeArticles'],
            ],
            Tag::class => [
                // A restricted tag nobody has been granted access to.
                ['id' => 9, 'name' => 'Staff', 'slug' => 'staff', 'position' => 0, 'is_restricted' => true, 'is_hidden' => false],
            ],
            Discussion::class => [
                ['id' => self::OLD_DISCUSSION, 'title' => 'Old discussion', 'slug' => 'old-discussion', 'user_id' => self::WRITER, 'first_post_id' => 1, 'comment_count' => 1, 'created_at' => $old, 'last_posted_at' => $old],
                ['id' => self::FRESH_DISCUSSION, 'title' => 'Fresh discussion', 'slug' => 'fresh-discussion', 'user_id' => self::WRITER, 'first_post_id' => 2, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now],
                ['id' => self::DISCUSSION_WITH_META, 'title' => 'Existing article', 'slug' => 'existing-article', 'user_id' => self::WRITER, 'first_post_id' => 3, 'comment_count' => 1, 'created_at' => $old, 'last_posted_at' => $old],
                ['id' => self::RESTRICTED_DISCUSSION, 'title' => 'Staff only', 'slug' => 'staff-only', 'user_id' => 1, 'first_post_id' => 4, 'comment_count' => 1, 'created_at' => $old, 'last_posted_at' => $old],
                ['id' => self::PENDING_ARTICLE, 'title' => 'Pending article', 'slug' => 'pending-article', 'user_id' => self::WRITER, 'first_post_id' => 5, 'comment_count' => 1, 'created_at' => $old, 'last_posted_at' => $old, 'is_private' => 1],
                ['id' => self::FRESH_PUBLISHED_ARTICLE, 'title' => 'Fresh published article', 'slug' => 'fresh-published-article', 'user_id' => self::WRITER, 'first_post_id' => 6, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => self::OLD_DISCUSSION, 'number' => 1, 'user_id' => self::WRITER, 'type' => 'comment', 'content' => '<t><p>Old.</p></t>', 'created_at' => $old],
                ['id' => 2, 'discussion_id' => self::FRESH_DISCUSSION, 'number' => 1, 'user_id' => self::WRITER, 'type' => 'comment', 'content' => '<t><p>Fresh.</p></t>', 'created_at' => $now],
                ['id' => 3, 'discussion_id' => self::DISCUSSION_WITH_META, 'number' => 1, 'user_id' => self::WRITER, 'type' => 'comment', 'content' => '<t><p>Existing.</p></t>', 'created_at' => $old],
                ['id' => 4, 'discussion_id' => self::RESTRICTED_DISCUSSION, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Secret.</p></t>', 'created_at' => $old],
                ['id' => 5, 'discussion_id' => self::PENDING_ARTICLE, 'number' => 1, 'user_id' => self::WRITER, 'type' => 'comment', 'content' => '<t><p>Pending.</p></t>', 'created_at' => $old],
                ['id' => 6, 'discussion_id' => self::FRESH_PUBLISHED_ARTICLE, 'number' => 1, 'user_id' => self::WRITER, 'type' => 'comment', 'content' => '<t><p>Published.</p></t>', 'created_at' => $now],
            ],
            'discussion_tag' => [
                ['discussion_id' => self::RESTRICTED_DISCUSSION, 'tag_id' => 9],
            ],
            'blog_meta' => [
                ['id' => 1, 'discussion_id' => self::DISCUSSION_WITH_META, 'summary' => 'Original summary.', 'is_featured' => 0, 'is_sized' => 0, 'is_pending_review' => 0],
                ['id' => 2, 'discussion_id' => self::PENDING_ARTICLE, 'summary' => 'Pending summary.', 'is_featured' => 0, 'is_sized' => 0, 'is_pending_review' => 1],
                ['id' => 3, 'discussion_id' => self::FRESH_PUBLISHED_ARTICLE, 'summary' => 'Published summary.', 'is_featured' => 0, 'is_sized' => 0, 'is_pending_review' => 0],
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

    #[Test]
    public function writer_can_attach_meta_to_an_existing_discussion(): void
    {
        $response = $this->postMeta(self::WRITER, self::OLD_DISCUSSION, ['summary' => 'A summary.']);

        $this->assertEquals(201, $response->getStatusCode());

        $meta = $this->database()->table('blog_meta')->where('discussion_id', self::OLD_DISCUSSION)->first();

        $this->assertNotNull($meta);
        $this->assertSame('A summary.', $meta->summary);
    }

    #[Test]
    public function converting_an_old_discussion_is_auto_approved_even_when_review_is_required(): void
    {
        $this->setting('blog_requires_review', '1');

        $this->postMeta(self::WRITER, self::OLD_DISCUSSION);

        $this->assertEquals(0, $this->database()->table('blog_meta')->where('discussion_id', self::OLD_DISCUSSION)->value('is_pending_review'));
    }

    #[Test]
    public function meta_for_a_fresh_discussion_is_pending_when_review_is_required(): void
    {
        $this->setting('blog_requires_review', '1');

        $this->postMeta(self::WRITER, self::FRESH_DISCUSSION);

        $this->assertEquals(1, $this->database()->table('blog_meta')->where('discussion_id', self::FRESH_DISCUSSION)->value('is_pending_review'));
    }

    #[Test]
    public function creating_meta_for_a_discussion_that_has_meta_updates_the_existing_record(): void
    {
        $response = $this->postMeta(self::WRITER, self::DISCUSSION_WITH_META, ['summary' => 'Replaced summary.']);

        $this->assertEquals(201, $response->getStatusCode());

        $rows = $this->database()->table('blog_meta')->where('discussion_id', self::DISCUSSION_WITH_META)->get();

        $this->assertCount(1, $rows, 'Expected no duplicate blog_meta rows');
        $this->assertEquals(1, $rows[0]->id, 'Expected the original record to be reused');
        $this->assertSame('Replaced summary.', $rows[0]->summary);
    }

    #[Test]
    public function plain_member_cannot_create_meta(): void
    {
        $response = $this->postMeta(2, self::OLD_DISCUSSION, ['summary' => 'Hijacked.']);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertNull($this->database()->table('blog_meta')->where('discussion_id', self::OLD_DISCUSSION)->first());
    }

    #[Test]
    public function the_discussion_relationship_is_required(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/blogMeta', [
                'authenticatedAs' => self::WRITER,
                'json'            => [
                    'data' => [
                        'type'       => 'blogMeta',
                        'attributes' => ['summary' => 'Orphan meta.'],
                    ],
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
        // Only the fixture rows exist — no orphan was created.
        $this->assertEquals(3, $this->database()->table('blog_meta')->count());
    }

    #[Test]
    public function writer_cannot_attach_meta_to_a_discussion_they_cannot_see(): void
    {
        foreach ([[], ['summary' => 'Sneaky.']] as $attributes) {
            $response = $this->postMeta(self::WRITER, self::RESTRICTED_DISCUSSION, $attributes);

            $this->assertEquals(404, $response->getStatusCode());
            $this->assertEquals(404, $this->postMeta(self::WRITER, 999, $attributes)->getStatusCode());
        }

        $this->assertNull($this->database()->table('blog_meta')->where('discussion_id', self::RESTRICTED_DISCUSSION)->first());
    }

    #[Test]
    public function creating_meta_again_does_not_publish_a_pending_article(): void
    {
        $this->setting('blog_requires_review', '1');

        $response = $this->postMeta(self::WRITER, self::PENDING_ARTICLE, ['summary' => 'Resubmitted summary.']);

        $this->assertEquals(201, $response->getStatusCode());

        $meta = $this->database()->table('blog_meta')->where('discussion_id', self::PENDING_ARTICLE)->first();

        $this->assertEquals(1, $meta->is_pending_review);
        $this->assertSame('Resubmitted summary.', $meta->summary);

        $guest = $this->send($this->request('GET', '/api/discussions/'.self::PENDING_ARTICLE));

        $this->assertEquals(404, $guest->getStatusCode());
    }

    #[Test]
    public function creating_meta_again_does_not_publish_a_pending_article_once_review_is_no_longer_required(): void
    {
        $response = $this->postMeta(self::WRITER, self::PENDING_ARTICLE);

        $this->assertEquals(201, $response->getStatusCode());
        $this->assertEquals(1, $this->database()->table('blog_meta')->where('discussion_id', self::PENDING_ARTICLE)->value('is_pending_review'));
    }

    #[Test]
    public function creating_meta_again_keeps_a_published_article_published(): void
    {
        $this->setting('blog_requires_review', '1');

        $response = $this->postMeta(self::WRITER, self::FRESH_PUBLISHED_ARTICLE);

        $this->assertEquals(201, $response->getStatusCode());
        $this->assertEquals(0, $this->database()->table('blog_meta')->where('discussion_id', self::FRESH_PUBLISHED_ARTICLE)->value('is_pending_review'));
        $this->assertEquals(200, $this->send($this->request('GET', '/api/discussions/'.self::FRESH_PUBLISHED_ARTICLE))->getStatusCode());
    }

    #[Test]
    public function writer_cannot_create_or_replace_meta_on_another_authors_discussion(): void
    {
        $this->setting('blog_requires_review', '1');

        $before = $this->database()->table('blog_meta')->orderBy('id')->get()->toArray();

        foreach ([self::OLD_DISCUSSION, self::FRESH_DISCUSSION, self::FRESH_PUBLISHED_ARTICLE] as $discussionId) {
            foreach ([[], ['summary' => 'Hijacked.']] as $attributes) {
                $this->assertEquals(403, $this->postMeta(self::OTHER_WRITER, $discussionId, $attributes)->getStatusCode());
            }
        }

        $this->assertEquals($before, $this->database()->table('blog_meta')->orderBy('id')->get()->toArray());
    }

    #[Test]
    public function a_dotted_key_cannot_point_the_request_at_another_articles_meta(): void
    {
        $before = $this->database()->table('blog_meta')->orderBy('id')->get()->toArray();

        $response = $this->send(
            $this->request('POST', '/api/blogMeta', [
                'authenticatedAs' => self::WRITER,
                'json'            => [
                    'data.relationships.discussion.data.id' => (string) self::PENDING_ARTICLE,
                    'data'                                  => [
                        'type'          => 'blogMeta',
                        'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => (string) self::OLD_DISCUSSION]]],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());
        $this->assertTrue($this->database()->table('blog_meta')->where('discussion_id', self::OLD_DISCUSSION)->exists());

        $after = $this->database()->table('blog_meta')->where('discussion_id', '!=', self::OLD_DISCUSSION)->orderBy('id')->get()->toArray();

        $this->assertEquals($before, $after);
        $this->assertEquals(404, $this->send($this->request('GET', '/api/discussions/'.self::PENDING_ARTICLE))->getStatusCode());
    }

    #[Test]
    public function an_integer_discussion_id_updates_the_existing_record(): void
    {
        $response = $this->send(
            $this->request('POST', '/api/blogMeta', [
                'authenticatedAs' => self::WRITER,
                'json'            => [
                    'data' => [
                        'type'          => 'blogMeta',
                        'attributes'    => ['summary' => 'Replaced summary.'],
                        'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => self::DISCUSSION_WITH_META]]],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());
        $this->assertSame(['Replaced summary.'], $this->database()->table('blog_meta')->where('discussion_id', self::DISCUSSION_WITH_META)->pluck('summary')->all());
    }
}
