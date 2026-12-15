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

class UpdateBlogMetaTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    const AUTHOR = 3;
    const OTHER_WRITER = 4;
    const APPROVER = 5; // writer who can approve, but not edit others' discussions
    const EDITOR = 6;   // writer who can edit anyone's posts
    const RENAMER = 7;  // writer who can rename anyone's discussions

    // Blog meta ids, equal to their discussion ids.
    const PENDING = 1;
    const PUBLISHED = 2;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'fof-blog');

        $now = Carbon::parse('2025-01-01 00:00:00');

        $users = [$this->normalUser()];
        $groups = [];
        $groupUser = [];
        $permissions = [];

        foreach ([self::AUTHOR => [], self::OTHER_WRITER => [], self::APPROVER => ['blog.canApprovePosts'], self::EDITOR => ['discussion.editPosts'], self::RENAMER => ['discussion.rename']] as $id => $extra) {
            $users[] = ['id' => $id, 'username' => "user$id", 'email' => "user$id@machine.local", 'is_email_confirmed' => 1];
            $groups[] = ['id' => 100 + $id, 'name_singular' => "Group$id", 'name_plural' => "Groups$id"];
            $groupUser[] = ['user_id' => $id, 'group_id' => 100 + $id];

            foreach (array_merge(['blog.writeArticles'], $extra) as $permission) {
                $permissions[] = ['group_id' => 100 + $id, 'permission' => $permission];
            }
        }

        $this->prepareDatabase([
            'users'            => $users,
            'groups'           => $groups,
            'group_user'       => $groupUser,
            'group_permission' => $permissions,
            'discussions'      => [
                ['id' => self::PENDING, 'title' => 'Pending article', 'slug' => 'pending-article', 'user_id' => self::AUTHOR, 'first_post_id' => 1, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'is_private' => 1],
                ['id' => self::PUBLISHED, 'title' => 'Published article', 'slug' => 'published-article', 'user_id' => self::AUTHOR, 'first_post_id' => 2, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'is_private' => 0],
            ],
            'posts' => [
                ['id' => 1, 'discussion_id' => self::PENDING, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Body.</p></t>', 'created_at' => $now],
                ['id' => 2, 'discussion_id' => self::PUBLISHED, 'number' => 1, 'user_id' => self::AUTHOR, 'type' => 'comment', 'content' => '<t><p>Body.</p></t>', 'created_at' => $now],
            ],
            'blog_meta' => [
                ['id' => self::PENDING, 'discussion_id' => self::PENDING, 'summary' => 'Original summary.', 'is_featured' => 0, 'is_sized' => 0, 'is_pending_review' => 1],
                ['id' => self::PUBLISHED, 'discussion_id' => self::PUBLISHED, 'summary' => 'Original summary.', 'is_featured' => 0, 'is_sized' => 0, 'is_pending_review' => 0],
            ],
        ]);

        $this->setting('blog_tags', '1');
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function patchMeta(int $authenticatedAs, int $id, array $attributes): \Psr\Http\Message\ResponseInterface
    {
        return $this->send(
            $this->request('PATCH', '/api/blogMeta/'.$id, [
                'authenticatedAs' => $authenticatedAs,
                'json'            => [
                    'data' => [
                        'type'       => 'blogMeta',
                        'id'         => (string) $id,
                        'attributes' => $attributes,
                    ],
                ],
            ])
        );
    }

    protected function summary(int $id): string
    {
        return $this->database()->table('blog_meta')->where('id', $id)->value('summary');
    }

    /**
     * @test
     */
    public function author_can_edit_their_article(): void
    {
        foreach ([self::PENDING, self::PUBLISHED] as $id) {
            $this->assertEquals(200, $this->patchMeta(self::AUTHOR, $id, ['summary' => 'Updated.', 'isPendingReview' => false])->getStatusCode());
            $this->assertSame('Updated.', $this->summary($id));
        }

        $this->assertEquals(1, $this->database()->table('blog_meta')->where('id', self::PENDING)->value('is_pending_review'));
    }

    /**
     * @test
     */
    public function writer_cannot_edit_another_authors_article(): void
    {
        foreach ([['summary' => 'Hijacked.'], ['featuredImage' => 'https://example.com/x.jpg'], ['isFeatured' => true], ['isSized' => true]] as $attributes) {
            $this->assertEquals(403, $this->patchMeta(self::OTHER_WRITER, self::PUBLISHED, $attributes)->getStatusCode());
        }

        $meta = $this->database()->table('blog_meta')->where('id', self::PUBLISHED)->first();

        $this->assertSame('Original summary.', $meta->summary);
        $this->assertNull($meta->featured_image);
        $this->assertEquals(0, $meta->is_featured);
        $this->assertEquals(0, $meta->is_sized);
    }

    /**
     * @test
     */
    public function writer_cannot_read_or_edit_meta_of_an_article_they_cannot_see(): void
    {
        foreach ([[], ['isPendingReview' => false], ['summary' => 'Hijacked.']] as $attributes) {
            $response = $this->patchMeta(self::OTHER_WRITER, self::PENDING, $attributes);
            $body = (string) $response->getBody();

            $this->assertEquals(404, $response->getStatusCode());
            $this->assertStringNotContainsString('Original summary.', $body);
            $this->assertStringNotContainsString('Pending article', $body);
        }

        $this->assertSame('Original summary.', $this->summary(self::PENDING));
    }

    /**
     * @test
     */
    public function writers_who_can_edit_the_discussion_can_edit_its_meta(): void
    {
        foreach ([self::EDITOR, self::RENAMER] as $actorId) {
            $this->assertEquals(200, $this->patchMeta($actorId, self::PUBLISHED, ['summary' => "Edited by $actorId."])->getStatusCode());
            $this->assertSame("Edited by $actorId.", $this->summary(self::PUBLISHED));
        }
    }

    /**
     * @test
     */
    public function approver_who_cannot_edit_the_discussion_can_only_approve(): void
    {
        $this->assertEquals(403, $this->patchMeta(self::APPROVER, self::PENDING, ['isPendingReview' => false, 'summary' => 'Hijacked.'])->getStatusCode());
        $this->assertSame('Original summary.', $this->summary(self::PENDING));
        $this->assertEquals(1, $this->database()->table('blog_meta')->where('id', self::PENDING)->value('is_pending_review'));

        $this->assertEquals(200, $this->patchMeta(self::APPROVER, self::PENDING, ['isPendingReview' => false])->getStatusCode());
        $this->assertEquals(0, $this->database()->table('blog_meta')->where('id', self::PENDING)->value('is_pending_review'));
    }

    /**
     * @test
     */
    public function approver_cannot_edit_through_dotted_keys(): void
    {
        $response = $this->send(
            $this->request('PATCH', '/api/blogMeta/'.self::PUBLISHED, [
                'authenticatedAs' => self::APPROVER,
                'json'            => [
                    'data' => [
                        'attributes'         => ['isPendingReview' => false],
                        'attributes.summary' => 'Hijacked.',
                    ],
                ],
            ])
        );

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertSame('Original summary.', $this->summary(self::PUBLISHED));
    }

    /**
     * @test
     */
    public function malformed_attributes_are_not_an_approval(): void
    {
        foreach ([null, 'isPendingReview'] as $attributes) {
            $response = $this->send(
                $this->request('PATCH', '/api/blogMeta/'.self::PENDING, [
                    'authenticatedAs' => self::APPROVER,
                    'json'            => ['data' => ['attributes' => $attributes]],
                ])
            );

            $this->assertEquals(403, $response->getStatusCode());
        }
    }
}
