<?php

use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('it reads a page and decodes its charset', function () {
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
});

test('redirects are followed and each hop is checked', function () {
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
});

test('too many redirects and error statuses fail', function () {
    Http::fake([
        'example.com/loop' => Http::response('', 302, ['Location' => '/loop']),
        'example.com/gone' => Http::response('', 404),
    ]);

    foreach (['loop', 'gone'] as $path) {
        $this->postJson('/api/meta', ['url' => "https://example.com/{$path}"])
            ->assertStatus(400)
            ->assertJson(['message' => '페이지 정보를 가져오지 못했습니다']);
    }
});

test('internal urls are refused before any request', function () {
    $this->postJson('/api/meta', ['url' => 'http://127.0.0.1/admin'])
        ->assertStatus(400)
        ->assertJson(['message' => '허용되지 않는 URL입니다']);

    Http::assertNothingSent();
});

test('a bookmark without a title takes it from the page', function () {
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
});

test('a page that cannot be read still saves the bookmark', function () {
    Http::fake(['example.com/*' => Http::response('', 500)]);

    $this->postJson('/api/bookmarks', ['url' => 'https://example.com/down'])
        ->assertCreated()
        ->assertJsonPath('title', 'https://example.com/down');
});

test('reading pages has a limit of its own', function () {
    Http::fake(['example.com/*' => Http::response('<title>x</title>', 200, ['Content-Type' => 'text/html'])]);
    $bookmark = Bookmark::factory()->for(auth()->user())->create();

    foreach (range(1, 30) as $i) {
        $this->postJson('/api/meta', ['url' => 'https://example.com/'])->assertOk();
    }

    $this->postJson('/api/meta', ['url' => 'https://example.com/'])->assertTooManyRequests();
    $this->postJson("/api/bookmarks/{$bookmark->id}/screenshot")->assertOk();
});

// Caching

test('a page pasted again is read from the cache, once for the form and the save together', function () {
    Http::fake(['example.com/*' => Http::response('<title>Queues</title>', 200, ['Content-Type' => 'text/html'])]);

    $this->postJson('/api/meta', ['url' => 'https://example.com/queues'])->assertJsonPath('title', 'Queues');
    $this->postJson('/api/meta', ['url' => 'https://example.com/queues'])->assertJsonPath('title', 'Queues');
    $this->postJson('/api/bookmarks', ['url' => 'https://example.com/queues'])->assertCreated()->assertJsonPath('title', 'Queues');

    Http::assertSentCount(1);
});

test('a page that could not be read is not cached', function () {
    Http::fake(['example.com/*' => Http::sequence()
        ->push('', 500)
        ->push('<title>Back up</title>', 200, ['Content-Type' => 'text/html'])]);

    $this->postJson('/api/meta', ['url' => 'https://example.com/flaky'])->assertStatus(400);
    $this->postJson('/api/meta', ['url' => 'https://example.com/flaky'])->assertJsonPath('title', 'Back up');
});

test('after an hour the old meta is served at once and refreshed after the response', function () {
    Http::fake(['example.com/*' => Http::sequence()
        ->push('<title>Old</title>', 200, ['Content-Type' => 'text/html'])
        ->push('<title>New</title>', 200, ['Content-Type' => 'text/html'])
        ->push('<title>Newest</title>', 200, ['Content-Type' => 'text/html'])]);
    $this->postJson('/api/meta', ['url' => 'https://example.com/post'])->assertJsonPath('title', 'Old');

    $this->travel(2)->hours();
    $this->postJson('/api/meta', ['url' => 'https://example.com/post'])->assertJsonPath('title', 'Old');
    $this->postJson('/api/meta', ['url' => 'https://example.com/post'])->assertJsonPath('title', 'New');

    // Past a day the value is gone, and the request waits for a fresh read.
    $this->travel(2)->days();
    $this->postJson('/api/meta', ['url' => 'https://example.com/post'])->assertJsonPath('title', 'Newest');
});
