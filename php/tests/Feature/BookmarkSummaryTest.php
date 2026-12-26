<?php

use App\Ai\Agents\BookmarkSummarizer;
use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->bookmark = Bookmark::factory()->for($this->user)->create([
        'url' => 'https://example.com/post',
        'title' => 'Octane 소개',
    ]);
});

test('the page text is summarized and stored', function () {
    Http::fake(['example.com/*' => Http::response(
        '<main><p>Octane keeps the app in memory.</p><script>steal()</script></main>', 200, ['Content-Type' => 'text/html'],
    )]);
    BookmarkSummarizer::fake(['Octane은 앱을 메모리에 올려 두고 요청을 처리한다.']);

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/summary")
        ->assertOk()
        ->assertJsonPath('summary', 'Octane은 앱을 메모리에 올려 두고 요청을 처리한다.')
        ->assertJsonPath('summarizedAt', fn ($at) => is_string($at));

    BookmarkSummarizer::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Title: Octane 소개')
        && str_contains($prompt->prompt, "<page>\nOctane keeps the app in memory.\n</page>")
        && ! str_contains($prompt->prompt, 'steal()'));

    expect($this->bookmark->fresh()->summary)->toBe('Octane은 앱을 메모리에 올려 두고 요청을 처리한다.');
});

test("another user's bookmark is not found", function () {
    BookmarkSummarizer::fake();
    $this->actingAs(User::factory()->create());

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/summary")->assertNotFound();

    BookmarkSummarizer::assertNeverPrompted();
});

test('a page without text is not sent to the model', function () {
    Http::fake(['example.com/*' => Http::response('<body><script>x()</script></body>', 200, ['Content-Type' => 'text/html'])]);
    BookmarkSummarizer::fake();

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/summary")
        ->assertStatus(422)
        ->assertJson(['message' => '요약할 본문이 없는 페이지입니다']);

    BookmarkSummarizer::assertNeverPrompted();
});

test('a page that cannot be fetched is a 400', function () {
    Http::fake(['example.com/*' => fn () => throw new ConnectionException('down')]);
    BookmarkSummarizer::fake();

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/summary")
        ->assertStatus(400)
        ->assertJson(['message' => '페이지를 가져오지 못했습니다']);
});

test('a bookmark pointing at an internal address is refused', function () {
    $this->bookmark->forceFill(['url' => 'http://169.254.169.254/latest/meta-data/'])->save();
    BookmarkSummarizer::fake();

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/summary")->assertStatus(400)
        ->assertJson(['message' => '허용되지 않는 URL입니다']);

    BookmarkSummarizer::assertNeverPrompted();
});

test('changing the url clears the old summary', function () {
    $this->bookmark->forceFill(['summary' => '예전 요약', 'summarized_at' => now()])->save();

    $this->patchJson("/api/bookmarks/{$this->bookmark->id}", ['url' => 'https://example.org/other'])
        ->assertOk()
        ->assertJsonPath('summary', null)
        ->assertJsonPath('summarizedAt', null);
});

test('summaries are rate limited per user', function () {
    Http::fake(['example.com/*' => Http::response('<p>Text</p>', 200, ['Content-Type' => 'text/html'])]);
    BookmarkSummarizer::fake(array_fill(0, 11, '요약'));

    foreach (range(1, 10) as $i) {
        $this->postJson("/api/bookmarks/{$this->bookmark->id}/summary")->assertOk();
    }

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/summary")->assertStatus(429);
});
