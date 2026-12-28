<?php

use App\Ai\Agents\BookmarkSummarizer;
use App\Ai\Agents\TagSuggester;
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
    Http::fake(['example.com/*' => Http::response(
        '<main><p>Octane keeps the app in memory.</p></main>', 200, ['Content-Type' => 'text/html'],
    )]);
});

/** Gives the user a tag on a fresh bookmark of theirs, so it counts as an existing tag. */
function tagUsedElsewhere(User $user, string $name): void
{
    $tag = $user->tags()->firstOrCreate(['name' => $name]);
    Bookmark::factory()->for($user)->create()->tags()->attach($tag);
}

test('suggestions come back marked as existing or new, and nothing is saved', function () {
    tagUsedElsewhere($this->user, 'php');
    TagSuggester::fake([['tags' => ['php', 'performance']]]);

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/tag-suggestions")
        ->assertOk()
        ->assertExactJson(['suggestions' => [
            ['name' => 'php', 'existing' => true],
            ['name' => 'performance', 'existing' => false],
        ]]);

    expect($this->bookmark->tags()->count())->toBe(0);
});

test("the prompt lists the user's tags and the bookmark's tags", function () {
    tagUsedElsewhere($this->user, 'php');
    tagUsedElsewhere($this->user, 'php');
    tagUsedElsewhere($this->user, 'rust');
    $this->bookmark->tags()->attach($this->user->tags()->firstOrCreate(['name' => 'laravel']));
    TagSuggester::fake([['tags' => []]]);

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/tag-suggestions")->assertOk();

    TagSuggester::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, "The user's existing tags: php, laravel, rust")
        && str_contains($prompt->prompt, 'Tags already on this bookmark: laravel')
        && str_contains($prompt->prompt, "<page>\nOctane keeps the app in memory.\n</page>"));
});

test('the reply is normalized, tags the bookmark has are dropped, and at most three are kept', function () {
    $this->bookmark->tags()->attach($this->user->tags()->firstOrCreate(['name' => 'laravel']));
    TagSuggester::fake([['tags' => [' PHP ', 'Laravel', 'php', '', str_repeat('a', 31), 'octane', 'workers', 'memory']]]);

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/tag-suggestions")
        ->assertOk()
        ->assertJsonPath('suggestions.*.name', ['php', 'octane', 'workers']);
});

test('a reply without a tags list gives no suggestions', function () {
    TagSuggester::fake([['labels' => ['php']]]);

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/tag-suggestions")
        ->assertOk()
        ->assertExactJson(['suggestions' => []]);
});

test("another user's bookmark is not found", function () {
    TagSuggester::fake();
    $this->actingAs(User::factory()->create());

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/tag-suggestions")->assertNotFound();

    TagSuggester::assertNeverPrompted();
});

test('a page without text is not sent to the model', function () {
    Http::fake(['example.org/*' => Http::response('<body><script>x()</script></body>', 200, ['Content-Type' => 'text/html'])]);
    $this->bookmark->forceFill(['url' => 'https://example.org/empty'])->save();
    TagSuggester::fake();

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/tag-suggestions")
        ->assertStatus(422)
        ->assertJson(['message' => '태그를 추천할 본문이 없는 페이지입니다']);

    TagSuggester::assertNeverPrompted();
});

test('a failed model call is a 502', function () {
    TagSuggester::fake([fn () => throw new ConnectionException('down')]);

    $this->postJson("/api/bookmarks/{$this->bookmark->id}/tag-suggestions")
        ->assertStatus(502)
        ->assertJson(['message' => 'AI 태그 추천을 만들지 못했습니다. 잠시 후 다시 시도해주세요']);
});

test('tag suggestions have their own rate limit', function () {
    TagSuggester::fake(array_fill(0, 11, ['tags' => ['php']]));

    foreach (range(1, 10) as $i) {
        $this->postJson("/api/bookmarks/{$this->bookmark->id}/tag-suggestions")->assertOk();
    }
    $this->postJson("/api/bookmarks/{$this->bookmark->id}/tag-suggestions")->assertStatus(429);

    // Summaries count separately.
    BookmarkSummarizer::fake(['요약']);
    $this->postJson("/api/bookmarks/{$this->bookmark->id}/summary")->assertOk();
});
