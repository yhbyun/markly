<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PageMetaApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
    }

    public function test_it_reads_a_page_and_decodes_its_charset(): void
    {
        Http::fake(['example.com/*' => Http::response(
            mb_convert_encoding('<title>한글 제목</title><meta name="description" content="설명">', 'EUC-KR', 'UTF-8'),
            200,
            ['Content-Type' => 'text/html; charset=euc-kr'],
        )]);

        $this->postJson('/api/meta', ['url' => 'https://example.com/post'])
            ->assertOk()
            ->assertExactJson([
                'url' => 'https://example.com/post',
                'title' => '한글 제목',
                'description' => '설명',
                'thumbnailUrl' => null,
                'faviconUrl' => 'https://example.com/favicon.ico',
            ]);
    }

    public function test_redirects_are_followed_and_each_hop_is_checked(): void
    {
        Http::fake([
            'example.com/start' => Http::response('', 302, ['Location' => '/final']),
            'example.com/final' => Http::response('<title>Final</title>', 200, ['Content-Type' => 'text/html']),
            'example.com/evil' => Http::response('', 301, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
        ]);

        $this->postJson('/api/meta', ['url' => 'https://example.com/start'])
            ->assertJson(['url' => 'https://example.com/final', 'title' => 'Final']);

        $this->postJson('/api/meta', ['url' => 'https://example.com/evil'])
            ->assertStatus(400)
            ->assertJson(['message' => '허용되지 않는 URL입니다']);
    }

    public function test_too_many_redirects_and_error_statuses_fail(): void
    {
        Http::fake([
            'example.com/loop' => Http::response('', 302, ['Location' => '/loop']),
            'example.com/gone' => Http::response('', 404),
        ]);

        foreach (['loop', 'gone'] as $path) {
            $this->postJson('/api/meta', ['url' => "https://example.com/{$path}"])
                ->assertStatus(400)
                ->assertJson(['message' => '페이지 정보를 가져오지 못했습니다']);
        }
    }

    public function test_internal_urls_are_refused_before_any_request(): void
    {
        $this->postJson('/api/meta', ['url' => 'http://127.0.0.1/admin'])
            ->assertStatus(400)
            ->assertJson(['message' => '허용되지 않는 URL입니다']);

        Http::assertNothingSent();
    }

    public function test_a_bookmark_without_a_title_takes_it_from_the_page(): void
    {
        Http::fake(['example.com/*' => Http::response(
            '<title>From the page</title><meta name="description" content="Page text"><link rel="icon" href="/i.png">',
            200,
            ['Content-Type' => 'text/html'],
        )]);

        $this->postJson('/api/bookmarks', ['url' => 'https://example.com/a', 'description' => null])
            ->assertCreated()
            ->assertJson([
                'title' => 'From the page',
                'description' => null, // sent as null: the user's choice wins
                'faviconUrl' => 'https://example.com/i.png',
            ]);
    }

    public function test_a_page_that_cannot_be_read_still_saves_the_bookmark(): void
    {
        Http::fake(['example.com/*' => Http::response('', 500)]);

        $this->postJson('/api/bookmarks', ['url' => 'https://example.com/down'])
            ->assertCreated()
            ->assertJsonPath('title', 'https://example.com/down');
    }
}
