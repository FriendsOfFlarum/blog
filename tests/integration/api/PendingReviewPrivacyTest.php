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
use Flarum\User\User;
use FoF\Blog\BlogMeta;
use PHPUnit\Framework\Attributes\Test;

class PendingReviewPrivacyTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    const AUTHOR = 3;
    const APPROVER = 4; // writer who can approve, but has no other moderation rights
    const MEMBER = 2;

    const BLOG_TAG = 1;
    const OLD_ARTICLE = 1; // published, and the tag's latest until a newer one is
    const FRESH_DISCUSSION = 2; // in the general tag, without meta

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'fof-blog');

        $old = Carbon::parse('2025-01-01 00:00:00');
        $now = Carbon::now()->subSeconds(15); // past the flood limit, still fresh

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => self::AUTHOR, 'username' => 'author', 'email' => 'author@machine.local', 'is_email_confirmed' => 1, 'discussion_count' => 2],
                ['id' => self::APPROVER, 'username' => 'approver', 'email' => 'approver@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 100, 'name_singular' => 'Writer', 'name_plural' => 'Writers'],
                ['id' => 101, 'name_singular' => 'Approver', 'name_plural' => 'Approvers'],
            ],
            'group_user' => [
                ['user_id' => self::AUTHOR, 'group_id' => 100],
                ['user_id' => self::APPROVER, 'group_id' => 101],
            ],
            'group_permission' => [
                ['group_id' => 100, 'permission' => 'blog.writeArticles'],
                ['group_id' => 101, 'permission' => 'blog.writeArticles'],
                ['group_id' => 101, 'permission' => 'blog.canApprovePosts'],
            ],
            Tag::class => [
                ['id' => self::BLOG_TAG, 'name' => 'Blog', 'slug' => 'blog', 'position' => 0, 'is_restricted' => false, 'is_hidden' => false, 'discussion_count' => 1, 'last_posted_at' => $old, 'last_posted_discussion_id' => self::OLD_ARTICLE, 'last_posted_user_id' => self::AUTHOR],
                ['id' => 2, 'name' => 'General', 'slug' => 'general', 'position' => 1, 'is_restricted' => false, 'is_hidden' => false, 'discussion_count' => 1, 'last_posted_at' => $now, 'last_posted_discussion_id' => self::FRESH_DISCUSSION, 'last_posted_user_id' => self::AUTHOR],
            ],
            Discussion::class => [
                ['id' => self::OLD_ARTICLE, 'title' => 'Old article', 'slug' => 'old-article', 'user_id' => self::AUTHOR, 'first_post_id' => 1, 'comment_count' => 1, 'created_at' => $old, 'last_posted_at' => $old, 'last_posted_user_id' => self::AUTHOR, 'is_private' => 0],
                ['id' => self::FRESH_DISCUSSION, 'title' => 'Fresh discussion', 'slug' => 'fresh-discussion', 'user_id' => self::AUTHOR, 'first_post_id' => 2, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'last_posted_user_id' => self::AUTHOR, 'is_private' => 0],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => self::OLD_ARTICLE, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Old.</p></t>', 'created_at' => $old],
                ['id' => 2, 'discussion_id' => self::FRESH_DISCUSSION, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Fresh.</p></t>', 'created_at' => $now],
            ],
            'discussion_tag' => [
                ['discussion_id' => self::OLD_ARTICLE, 'tag_id' => self::BLOG_TAG],
                ['discussion_id' => self::FRESH_DISCUSSION, 'tag_id' => 2],
            ],
            'blog_meta' => [
                ['id' => 1, 'discussion_id' => self::OLD_ARTICLE, 'is_featured' => 0, 'is_sized' => 0, 'is_pending_review' => 0],
            ],
        ]);

        $this->setting('blog_tags', '1');
        $this->setting('blog_requires_review', '1');

        // As in AuditTest: without these, the first test of a fresh suite has no tag limits.
        $this->setting('flarum-tags.min_primary_tags', '1');
        $this->setting('flarum-tags.max_primary_tags', '1');
        $this->setting('flarum-tags.min_secondary_tags', '0');
        $this->setting('flarum-tags.max_secondary_tags', '3');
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

    protected function createArticle(int $actorId = self::AUTHOR): int
    {
        $response = $this->api('POST', '/api/discussions', $actorId, [
            'type'          => 'discussions',
            'attributes'    => ['title' => 'Secret article', 'content' => 'Long enough to pass validation.'],
            'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => (string) self::BLOG_TAG]]]],
        ]);

        $this->assertEquals(201, $response->getStatusCode());

        return (int) json_decode((string) $response->getBody(), true)['data']['id'];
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

    #[Test]
    public function a_pending_article_is_private_and_left_out_of_its_tag(): void
    {
        $id = $this->createArticle();

        $this->assertPrivate(true, $id);
        $this->assertTag(self::BLOG_TAG, 1, self::OLD_ARTICLE);
        $this->assertAuthorDiscussionCount(2);

        foreach ([null, self::MEMBER] as $actorId) {
            $body = (string) $this->api('GET', '/api/tags?include=lastPostedDiscussion', $actorId)->getBody();

            $this->assertStringContainsString('Old article', $body);
            $this->assertStringNotContainsString('Secret article', $body);
            $this->assertEquals(404, $this->api('GET', "/api/discussions/$id", $actorId)->getStatusCode());
        }

        foreach ([self::AUTHOR, self::APPROVER] as $actorId) {
            $this->assertEquals(200, $this->api('GET', "/api/discussions/$id", $actorId)->getStatusCode());
        }
    }

    #[Test]
    public function approving_an_article_makes_it_public_and_updates_its_tag(): void
    {
        $id = $this->createArticle();

        $this->approve($id);

        $this->assertPrivate(false, $id);
        $this->assertTag(self::BLOG_TAG, 2, $id);
        $this->assertAuthorDiscussionCount(3);
        $this->assertEquals(200, $this->api('GET', "/api/discussions/$id", null)->getStatusCode());
    }

    #[Test]
    public function an_article_that_needs_no_review_is_public_at_once(): void
    {
        $this->setting('blog_requires_review', '0');

        $id = $this->createArticle();

        $this->assertPrivate(false, $id);
        $this->assertTag(self::BLOG_TAG, 2, $id);
    }

    #[Test]
    public function a_discussion_that_becomes_pending_leaves_its_tag(): void
    {
        $response = $this->api('POST', '/api/blogMeta', self::AUTHOR, [
            'type'          => 'blogMeta',
            'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => (string) self::FRESH_DISCUSSION]]],
        ]);

        $this->assertEquals(201, $response->getStatusCode());
        $this->assertPrivate(true, self::FRESH_DISCUSSION);
        $this->assertTag(2, 0, null);
        $this->assertAuthorDiscussionCount(1);

        $this->approve(self::FRESH_DISCUSSION);

        $this->assertPrivate(false, self::FRESH_DISCUSSION);
        $this->assertTag(2, 1, self::FRESH_DISCUSSION);
        $this->assertAuthorDiscussionCount(2);
    }

    #[Test]
    public function a_hidden_article_is_not_counted_when_approved(): void
    {
        $id = $this->createArticle();

        $this->api('PATCH', "/api/discussions/$id", 1, ['type' => 'discussions', 'id' => (string) $id, 'attributes' => ['isHidden' => true]]);
        $this->assertPrivate(true, $id);

        $metaId = $this->database()->table('blog_meta')->where('discussion_id', $id)->value('id');
        $this->api('PATCH', "/api/blogMeta/$metaId", 1, ['type' => 'blogMeta', 'id' => (string) $metaId, 'attributes' => ['isPendingReview' => false]]);

        $this->assertPrivate(false, $id);
        $this->assertTag(self::BLOG_TAG, 1, self::OLD_ARTICLE);
    }

    #[Test]
    public function the_migration_corrects_articles_that_were_already_pending(): void
    {
        $db = $this->database();
        $db->table('blog_meta')->insert(['discussion_id' => self::FRESH_DISCUSSION, 'is_pending_review' => 1]);

        $migration = require __DIR__.'/../../../migrations/2026_12_15_000000_mark_pending_articles_private.php';

        // Twice, as running it again must change nothing.
        foreach ([1, 2] as $run) {
            $migration['up']($db->getSchemaBuilder());

            $this->assertPrivate(true, self::FRESH_DISCUSSION);
            $this->assertPrivate(false, self::OLD_ARTICLE);
            $this->assertTag(self::BLOG_TAG, 1, self::OLD_ARTICLE);
            $this->assertTag(2, 0, null);
            $this->assertAuthorDiscussionCount(1);
        }
    }

    #[Test]
    public function the_migration_finishes_a_run_that_was_interrupted(): void
    {
        $db = $this->database();
        $db->table('blog_meta')->insert(['discussion_id' => self::FRESH_DISCUSSION, 'is_pending_review' => 1]);
        $db->table('discussions')->where('id', self::FRESH_DISCUSSION)->update(['is_private' => 1]);

        $migration = require __DIR__.'/../../../migrations/2026_12_15_000000_mark_pending_articles_private.php';
        $migration['up']($db->getSchemaBuilder());

        $this->assertTag(2, 0, null);
        $this->assertAuthorDiscussionCount(1);
    }

    #[Test]
    public function reverting_the_migration_leaves_pending_articles_to_moderators(): void
    {
        $id = $this->createArticle();

        $db = $this->database();
        $migration = require __DIR__.'/../../../migrations/2026_12_15_000000_mark_pending_articles_private.php';
        $migration['down']($db->getSchemaBuilder());

        $this->assertPrivate(false, $id);
        $this->assertNotNull($db->table('discussions')->where('id', $id)->value('hidden_at'));
        $this->assertNull($db->table('discussions')->where('id', self::OLD_ARTICLE)->value('hidden_at'));
        $this->assertTag(self::BLOG_TAG, 1, self::OLD_ARTICLE);
        $this->assertAuthorDiscussionCount(3);

        // Uninstalling goes on to drop the review state.
        $db->table('blog_meta')->delete();

        $this->assertEquals(404, $this->api('GET', "/api/discussions/$id", null)->getStatusCode());
        $this->assertEquals(404, $this->api('GET', "/api/discussions/$id", self::MEMBER)->getStatusCode());
        $this->assertEquals(200, $this->api('GET', "/api/discussions/$id", 1)->getStatusCode());
    }

    #[Test]
    public function creating_an_article_with_seo_enabled_returns_its_first_post(): void
    {
        $this->extension('fof-seo');

        $response = $this->api('POST', '/api/discussions', self::AUTHOR, [
            'type'          => 'discussions',
            'attributes'    => ['title' => 'Secret article', 'content' => 'Long enough to pass validation.'],
            'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => (string) self::BLOG_TAG]]]],
        ]);

        $data = json_decode((string) $response->getBody(), true)['data'];

        $this->assertNotNull($data['relationships']['firstPost']['data'] ?? null);

        $description = $this->database()->table('seo_meta')->where('object_type', 'discussions')->where('object_id', $data['id'])->value('description');
        $this->assertStringContainsString('Long enough', (string) $description);
    }

    /**
     * Stands in for another extension that keeps some discussions private, such as Approval.
     */
    protected function holdDiscussionsTitled(string $title): void
    {
        $this->extend(
            (new Extend\ModelPrivate(Discussion::class))
                ->checker(fn (Discussion $discussion) => $discussion->title === $title)
        );
    }

    #[Test]
    public function an_article_another_extension_keeps_private_is_not_counted_when_approved(): void
    {
        $this->holdDiscussionsTitled('Secret article');

        $id = $this->createArticle();
        $this->approve($id);

        $this->assertPrivate(true, $id);
        $this->assertTag(self::BLOG_TAG, 1, self::OLD_ARTICLE);
        $this->assertAuthorDiscussionCount(2);
    }

    #[Test]
    public function approving_uses_the_current_state_of_the_discussion(): void
    {
        $this->holdDiscussionsTitled('Secret article');

        $id = $this->createArticle();

        $meta = BlogMeta::where('discussion_id', $id)->with('discussion')->firstOrFail();

        // The other extension lets go of it in the meantime.
        $this->database()->table('discussions')->where('id', $id)->update(['title' => 'Released article']);

        $meta->is_pending_review = false;
        $meta->save();

        $this->assertPrivate(false, $id);
        $this->assertTag(self::BLOG_TAG, 2, $id);
    }

    #[Test]
    public function an_article_stays_pending_when_its_discussion_cannot_be_saved(): void
    {
        $id = $this->createArticle();

        $meta = BlogMeta::where('discussion_id', $id)->firstOrFail();
        $meta->is_pending_review = false;

        Discussion::saving(function () {
            throw new \RuntimeException('Not saved');
        });

        try {
            $meta->save();
            $this->fail('The discussion should not have been saved.');
        } catch (\RuntimeException $e) {
            $this->assertEquals('Not saved', $e->getMessage());
        }

        $this->assertEquals(1, $this->database()->table('blog_meta')->where('discussion_id', $id)->value('is_pending_review'));
        $this->assertPrivate(true, $id);
    }
}
