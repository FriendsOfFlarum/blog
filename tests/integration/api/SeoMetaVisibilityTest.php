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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class SeoMetaVisibilityTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    const ADMIN = 1;
    const SEO_MANAGER = 3; // non-admin with fof-seo.canConfigure

    // Different ids for the discussion, blog meta and SEO meta of an article,
    // so that a mix-up between them shows.
    const PUBLISHED = ['blogMeta' => 11, 'seoMeta' => 21];
    const PENDING = ['blogMeta' => 12, 'seoMeta' => 22];
    const RESTRICTED = ['blogMeta' => 13, 'seoMeta' => 23];

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'fof-seo', 'fof-blog');

        $now = Carbon::parse('2025-01-01 00:00:00');

        $this->prepareDatabase([
            User::class => [
                ['id' => self::SEO_MANAGER, 'username' => 'seomanager', 'email' => 'seomanager@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 100, 'name_singular' => 'SEO Manager', 'name_plural' => 'SEO Managers'],
            ],
            'group_user' => [
                ['user_id' => self::SEO_MANAGER, 'group_id' => 100],
            ],
            'group_permission' => [
                ['group_id' => 100, 'permission' => 'fof-seo.canConfigure'],
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'Blog', 'slug' => 'blog', 'position' => 0, 'is_restricted' => false],
                ['id' => 2, 'name' => 'Staff', 'slug' => 'staff', 'position' => 1, 'is_restricted' => true],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Published article', 'slug' => 'published', 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'is_private' => 0],
                ['id' => 2, 'title' => 'Pending article', 'slug' => 'pending', 'user_id' => 1, 'first_post_id' => 2, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'is_private' => 1],
                ['id' => 3, 'title' => 'Restricted article', 'slug' => 'restricted', 'user_id' => 1, 'first_post_id' => 3, 'comment_count' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'is_private' => 0],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Published.</p></t>', 'created_at' => $now],
                ['id' => 2, 'discussion_id' => 2, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Pending.</p></t>', 'created_at' => $now],
                ['id' => 3, 'discussion_id' => 3, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Restricted.</p></t>', 'created_at' => $now],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
                ['discussion_id' => 2, 'tag_id' => 1],
                ['discussion_id' => 3, 'tag_id' => 2],
            ],
            'blog_meta' => [
                ['id' => self::PUBLISHED['blogMeta'], 'discussion_id' => 1, 'summary' => 'Published summary', 'is_pending_review' => 0],
                ['id' => self::PENDING['blogMeta'], 'discussion_id' => 2, 'summary' => 'Pending summary', 'is_pending_review' => 1],
                ['id' => self::RESTRICTED['blogMeta'], 'discussion_id' => 3, 'summary' => 'Restricted summary', 'is_pending_review' => 0],
            ],
            'seo_meta' => [
                ['id' => self::PUBLISHED['seoMeta'], 'object_type' => 'blogs', 'object_id' => self::PUBLISHED['blogMeta'], 'auto_update_data' => 1, 'title' => 'Published article', 'created_at' => $now],
                ['id' => self::PENDING['seoMeta'], 'object_type' => 'blogs', 'object_id' => self::PENDING['blogMeta'], 'auto_update_data' => 1, 'title' => 'Pending article', 'created_at' => $now],
                ['id' => self::RESTRICTED['seoMeta'], 'object_type' => 'blogs', 'object_id' => self::RESTRICTED['blogMeta'], 'auto_update_data' => 1, 'title' => 'Restricted article', 'created_at' => $now],
            ],
        ]);

        $this->setting('blog_tags', '1|2');
    }

    /**
     * @return array<string, array{array{blogMeta: int, seoMeta: int}}>
     */
    public static function articlesTheSeoManagerCannotSee(): array
    {
        return [
            'pending review'      => [self::PENDING],
            'in a restricted tag' => [self::RESTRICTED],
        ];
    }

    protected function show(int|string $id, int $actorId): ResponseInterface
    {
        return $this->send($this->request('GET', "/api/seo_meta/$id", ['authenticatedAs' => $actorId]));
    }

    protected function update(int|string $id, int $actorId): ResponseInterface
    {
        return $this->send($this->request('PATCH', "/api/seo_meta/$id", [
            'authenticatedAs' => $actorId,
            'json'            => [
                'data' => [
                    'type'       => 'seoMeta',
                    'id'         => (string) $id,
                    'attributes' => ['autoUpdateData' => false, 'title' => 'Changed'],
                ],
            ],
        ]));
    }

    protected function storedTitle(int $seoMetaId): string
    {
        return $this->database()->table('seo_meta')->where('id', $seoMetaId)->value('title');
    }

    /**
     * @return int[]
     */
    protected function listedIds(int $actorId): array
    {
        $response = $this->send($this->request('GET', '/api/seo_meta', ['authenticatedAs' => $actorId]));

        $this->assertSame(200, $response->getStatusCode());

        $articles = array_filter(
            json_decode((string) $response->getBody(), true)['data'],
            fn (array $meta) => $meta['attributes']['objectType'] === 'blogs'
        );

        $ids = array_map(intval(...), array_column($articles, 'id'));
        sort($ids);

        return $ids;
    }

    #[Test]
    public function seo_meta_of_a_visible_article_can_be_read_and_updated(): void
    {
        $byObject = $this->show('blogs-'.self::PUBLISHED['blogMeta'], self::SEO_MANAGER);

        $this->assertSame(200, $byObject->getStatusCode());
        $this->assertSame((string) self::PUBLISHED['seoMeta'], json_decode((string) $byObject->getBody(), true)['data']['id']);
        $this->assertSame(200, $this->show(self::PUBLISHED['seoMeta'], self::SEO_MANAGER)->getStatusCode());

        $this->assertSame(200, $this->update(self::PUBLISHED['seoMeta'], self::SEO_MANAGER)->getStatusCode());
        $this->assertSame('Changed', $this->storedTitle(self::PUBLISHED['seoMeta']));
    }

    #[Test]
    public function seo_meta_is_created_for_a_visible_article_that_has_none(): void
    {
        $this->app();
        $this->database()->table('seo_meta')->where('object_type', 'blogs')->delete();

        $response = $this->show('blogs-'.self::PUBLISHED['blogMeta'], self::SEO_MANAGER);

        $this->assertSame(200, $response->getStatusCode());

        $attributes = json_decode((string) $response->getBody(), true)['data']['attributes'];

        $this->assertSame('Published article', $attributes['title']);
        $this->assertSame('Published summary', $attributes['description']);
    }

    /**
     * @param array{blogMeta: int, seoMeta: int} $article
     */
    #[Test]
    #[DataProvider('articlesTheSeoManagerCannotSee')]
    public function seo_meta_of_an_article_the_user_cannot_see_is_not_found(array $article): void
    {
        foreach (['blogs-'.$article['blogMeta'], $article['seoMeta']] as $id) {
            $this->assertSame(404, $this->show($id, self::SEO_MANAGER)->getStatusCode(), "read $id");
            $this->assertSame(404, $this->update($id, self::SEO_MANAGER)->getStatusCode(), "update $id");
        }

        $this->assertNotSame('Changed', $this->storedTitle($article['seoMeta']));
    }

    /**
     * @param array{blogMeta: int, seoMeta: int} $article
     */
    #[Test]
    #[DataProvider('articlesTheSeoManagerCannotSee')]
    public function seo_meta_is_not_created_for_an_article_the_user_cannot_see(array $article): void
    {
        $this->app();
        $this->database()->table('seo_meta')->where('object_type', 'blogs')->delete();

        $this->assertSame(404, $this->show('blogs-'.$article['blogMeta'], self::SEO_MANAGER)->getStatusCode());
        $this->assertSame(0, $this->database()->table('seo_meta')->where('object_type', 'blogs')->count());
    }

    #[Test]
    public function the_list_leaves_out_articles_the_user_cannot_see(): void
    {
        $this->assertSame([self::PUBLISHED['seoMeta']], $this->listedIds(self::SEO_MANAGER));
    }

    /**
     * @param array{blogMeta: int, seoMeta: int} $article
     */
    #[Test]
    #[DataProvider('articlesTheSeoManagerCannotSee')]
    public function admins_reach_the_seo_meta_of_every_article(array $article): void
    {
        $this->assertSame(200, $this->show('blogs-'.$article['blogMeta'], self::ADMIN)->getStatusCode());
        $this->assertSame(200, $this->show($article['seoMeta'], self::ADMIN)->getStatusCode());
        $this->assertSame(200, $this->update($article['seoMeta'], self::ADMIN)->getStatusCode());
        $this->assertSame('Changed', $this->storedTitle($article['seoMeta']));
    }

    #[Test]
    public function the_list_has_every_article_for_admins(): void
    {
        $this->assertSame(
            [self::PUBLISHED['seoMeta'], self::PENDING['seoMeta'], self::RESTRICTED['seoMeta']],
            $this->listedIds(self::ADMIN)
        );
    }
}
