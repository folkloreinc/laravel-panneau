<?php

namespace Panneau\Tests\Feature\Http;

use LogicException;
use Panneau\Actions\LinkAction;
use Panneau\Resources\ResourceRegistry;
use TestApp\Models\Post;
use TestApp\Panneau\Resources\PostsResource;

/**
 * The page of an item on the site: `siteUrl` on its items (panneau-js decision 0131).
 */
class SiteUrlTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(ResourceRegistry::class)->register([SitePosts::class]);
    }

    public function test_the_items_of_a_list_have_the_url_of_their_page(): void
    {
        $published = $this->createPost(['title' => 'A published', 'status' => 'published']);
        $this->createPost(['title' => 'B draft', 'status' => 'draft']);

        $data = $this->getJson(self::API.'/resources/site-posts?sort=title')->assertOk()->json('data');

        $this->assertSame('https://example.com/posts/'.$published->id, $data[0]['siteUrl']);
        // An item without a page leaves it out
        $this->assertArrayNotHasKey('siteUrl', $data[1]);
        // Whatever fields are asked for
        $data = $this->getJson(self::API.'/resources/site-posts?sort=title&fields=title')->assertOk()->json('data');
        $this->assertSame(['id', 'version', 'abilities', 'siteUrl', 'title'], array_keys($data[0]));
        $this->assertSame(['id', 'version', 'abilities', 'title'], array_keys($data[1]));
    }

    public function test_an_item_and_its_header_have_the_url_of_its_page(): void
    {
        $post = $this->createPost(['title' => 'Spring', 'status' => 'published']);
        $url = 'https://example.com/posts/'.$post->id;

        $this->assertSame($url, $this->getJson(self::API.'/resources/site-posts/'.$post->id)->assertOk()->json('data.siteUrl'));
        $this->assertSame($url, $this->getJson(self::API.'/resources/site-posts/'.$post->id.'/header')->assertOk()->json('data.siteUrl'));
    }

    public function test_a_resource_without_pages_gives_no_url(): void
    {
        $post = $this->createPost(['status' => 'published']);

        $this->assertArrayNotHasKey('siteUrl', $this->getJson(self::API.'/resources/posts/'.$post->id)->assertOk()->json('data'));
        $this->assertArrayNotHasKey('siteUrl', $this->getJson(self::API.'/resources/posts')->assertOk()->json('data.0'));
    }

    public function test_a_request_can_not_set_the_url(): void
    {
        $post = $this->createPost(['title' => 'Spring', 'status' => 'draft']);

        $this->patchJson(self::API.'/resources/site-posts/'.$post->id, ['title' => 'Summer', 'siteUrl' => 'https://evil.example/'])
            ->assertOk()
            ->assertJsonMissingPath('data.siteUrl');
        $this->assertSame('Summer', Post::query()->findOrFail($post->id)->title);

        $created = $this->postJson(self::API.'/resources/site-posts', ['title' => 'New', 'status' => 'published', 'preview_password' => 'preview-123', 'siteUrl' => 'https://evil.example/'])
            ->assertCreated()
            ->json('data');
        $this->assertSame('https://example.com/posts/'.$created['id'], $created['siteUrl']);
    }

    public function test_visit_is_a_built_in_link(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('the built-in one needs no declaration, and opens the siteUrl() of the resource');

        LinkAction::make('visit')->toDefinition();
    }
}

class SitePosts extends PostsResource
{
    public function id(): string
    {
        return 'site-posts';
    }

    public function siteUrl(object $item): ?string
    {
        return $item instanceof Post && $item->status === 'published'
            ? 'https://example.com/posts/'.$item->getKey()
            : null;
    }
}
