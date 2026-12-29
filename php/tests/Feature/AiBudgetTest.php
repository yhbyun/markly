<?php

use App\Ai\Agents\BookmarkAssistant;
use App\Ai\Agents\BookmarkSummarizer;
use App\Ai\Agents\TagSuggester;
use App\Jobs\AnalyzeBookmark;
use App\Models\Bookmark;
use App\Models\User;
use App\Services\PageText;
use App\Support\AiBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\StructuredTextResponse;
use Laravel\Ai\Responses\TextResponse;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['markly.ai.tokens_per_day' => 10_000]);
    $this->user = User::factory()->create();
});

/** A fake model reply that reports the tokens it used, like a real one does. */
function reply(string $text, int $in, int $out): TextResponse
{
    return new TextResponse($text, new TextUsage($in, $out), new Meta('anthropic', 'claude-haiku-5-5'));
}

/** Spends $tokens of the user's budget, $hoursAgo hours ago. */
function spent(User $user, int $tokens, int $hoursAgo = 1): void
{
    $user->aiUsages()->create(['feature' => 'ask', 'input_tokens' => $tokens, 'output_tokens' => 0])
        ->forceFill(['created_at' => now()->subHours($hoursAgo)])->save();
}

// Recording

test('a question records the tokens of the whole run', function () {
    BookmarkAssistant::fake([reply('답이에요.', 1_500, 120)]);

    $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'Octane?'])->assertOk();

    expect($this->user->aiUsages()->sole()->only(['feature', 'model', 'input_tokens', 'output_tokens']))
        ->toBe(['feature' => 'ask', 'model' => 'claude-haiku-5-5', 'input_tokens' => 1_500, 'output_tokens' => 120]);
});

test('a streamed question records its tokens once the stream ends', function () {
    BookmarkAssistant::fake([reply('스트림 답이에요.', 900, 40)]);

    $response = $this->actingAs($this->user)
        ->postJson('/api/ask', ['question' => 'Octane?'], ['Accept' => 'text/event-stream'])
        ->assertOk();
    expect($this->user->aiUsages()->count())->toBe(0);

    $response->streamedContent();

    expect($this->user->aiUsages()->sole()->only(['feature', 'input_tokens', 'output_tokens']))
        ->toBe(['feature' => 'ask', 'input_tokens' => 900, 'output_tokens' => 40]);
});

test('an analysis records the summary and the tag run separately', function () {
    Http::fake(['example.com/*' => Http::response('<main><p>Octane keeps the app in memory.</p></main>', 200, ['Content-Type' => 'text/html'])]);
    $bookmark = Bookmark::factory()->for($this->user)->create(['url' => 'https://example.com/post', 'ai_status' => 'pending']);
    BookmarkSummarizer::fake([reply('요약.', 2_000, 90)]);
    TagSuggester::fake([new StructuredTextResponse(['tags' => ['php']], '{"tags":["php"]}', new TextUsage(2_100, 15), new Meta('anthropic', 'claude-haiku-5-5'))]);

    (new AnalyzeBookmark($bookmark->id, $bookmark->url))->handle(app(PageText::class));

    expect($this->user->aiUsages()->orderBy('id')->get(['feature', 'input_tokens', 'output_tokens'])->toArray())->toBe([
        ['feature' => 'summary', 'input_tokens' => 2_000, 'output_tokens' => 90],
        ['feature' => 'tags', 'input_tokens' => 2_100, 'output_tokens' => 15],
    ])->and(AiBudget::used($this->user))->toBe(4_205);
});

// The limit

test('only the last 24 hours count', function () {
    spent($this->user, 7_000, hoursAgo: 25);
    spent($this->user, 3_000, hoursAgo: 23);
    spent(User::factory()->create(), 9_000);

    $this->actingAs($this->user)->getJson('/api/ai/usage')
        ->assertOk()
        ->assertExactJson(['used' => 3_000, 'limit' => 10_000]);
});

test('the usage endpoint needs a signed-in user', function () {
    $this->getJson('/api/ai/usage')->assertUnauthorized();
});

test('a question past the limit is refused before the model is called', function () {
    BookmarkAssistant::fake();
    spent($this->user, 10_000);

    $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'Octane?'])
        ->assertStatus(429)
        ->assertJson(['message' => AiBudget::MESSAGE]);
    $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'Octane?'], ['Accept' => 'text/event-stream'])
        ->assertStatus(429)
        ->assertJson(['message' => AiBudget::MESSAGE]);

    BookmarkAssistant::assertNeverPrompted();
});

test('the run that crosses the limit still finishes', function () {
    BookmarkAssistant::fake([reply('답이에요.', 3_000, 100)]);
    spent($this->user, 9_000);

    $this->actingAs($this->user)->postJson('/api/ask', ['question' => 'Octane?'])->assertOk();

    expect(AiBudget::used($this->user))->toBe(12_100);
    $this->actingAs($this->user)->postJson('/api/ask', ['question' => '하나 더'])->assertStatus(429);
});

test('an analysis request past the limit is refused and nothing is queued', function () {
    Queue::fake();
    $bookmark = Bookmark::factory()->for($this->user)->create(['ai_status' => 'ready', 'summary' => '예전 요약']);
    spent($this->user, 10_000);

    $this->actingAs($this->user)->postJson("/api/bookmarks/{$bookmark->id}/analysis")
        ->assertStatus(429)
        ->assertJson(['message' => AiBudget::MESSAGE]);

    Queue::assertNotPushed(AnalyzeBookmark::class);
    expect($bookmark->fresh()->only(['ai_status', 'summary']))->toBe(['ai_status' => 'ready', 'summary' => '예전 요약']);
});

test('a new bookmark past the limit is saved without an analysis', function () {
    Queue::fake();
    spent($this->user, 10_000);

    $this->actingAs($this->user)->postJson('/api/bookmarks', ['url' => 'https://example.com/new', 'title' => '새 글'])
        ->assertCreated()
        ->assertJsonPath('aiStatus', 'none');

    Queue::assertNotPushed(AnalyzeBookmark::class);
});

test('a queued analysis does not call the models once the budget is used up', function () {
    Http::fake();
    $bookmark = Bookmark::factory()->for($this->user)->create(['url' => 'https://example.com/post', 'ai_status' => 'pending']);
    BookmarkSummarizer::fake();
    TagSuggester::fake();
    spent($this->user, 10_000);

    (new AnalyzeBookmark($bookmark->id, $bookmark->url))->handle(app(PageText::class));

    expect($bookmark->fresh()->ai_status)->toBe('failed');
    BookmarkSummarizer::assertNeverPrompted();
    TagSuggester::assertNeverPrompted();
    Http::assertNothingSent();
});
