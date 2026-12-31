<?php

use App\Mcp\Servers\MarklyServer;
use App\Mcp\Tools\GetBookmark;
use App\Mcp\Tools\ListTags;
use App\Mcp\Tools\SearchBookmarks;
use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
});

function savedBookmark(User $user, array $attributes = [], array $tags = []): Bookmark
{
    $bookmark = Bookmark::factory()->for($user)->create($attributes);
    foreach ($tags as $name) {
        $bookmark->tags()->attach($user->tags()->firstOrCreate(['name' => $name]));
    }

    return $bookmark;
}

/** One JSON-RPC call to POST /mcp, the way an MCP client sends it. */
function mcpCall(string $method, array $params = [], ?string $token = null)
{
    return test()->withHeaders(array_filter([
        'Accept' => 'application/json, text/event-stream',
        'Authorization' => $token ? "Bearer {$token}" : null,
    ]))->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
}

// The tools

test('search finds the user\'s bookmarks by keyword and tag', function () {
    savedBookmark($this->user, ['title' => 'Octane in production', 'url' => 'https://example.com/octane'], ['php']);
    savedBookmark($this->user, ['title' => 'Rust ownership', 'url' => 'https://example.com/rust'], ['rust']);

    MarklyServer::actingAs($this->user)->tool(SearchBookmarks::class, ['query' => 'octane'])
        ->assertOk()
        ->assertSee('Octane in production')
        ->assertDontSee('Rust ownership');

    MarklyServer::actingAs($this->user)->tool(SearchBookmarks::class, ['query' => '', 'tag' => 'rust'])
        ->assertOk()
        ->assertSee('Rust ownership')
        ->assertDontSee('Octane in production');
});

test('search never returns another user\'s bookmarks', function () {
    savedBookmark(User::factory()->create(), ['title' => 'Octane secrets']);

    MarklyServer::actingAs($this->user)->tool(SearchBookmarks::class, ['query' => 'octane'])
        ->assertOk()
        ->assertSee('No bookmarks matched.')
        ->assertDontSee('Octane secrets');
});

test('search without a query is a tool error the client can read', function () {
    MarklyServer::actingAs($this->user)->tool(SearchBookmarks::class, [])
        ->assertHasErrors(['Pass "query"']);
});

test('get-bookmark returns the whole summary', function () {
    $summary = str_repeat('Octane keeps the app in memory. ', 30);
    $bookmark = savedBookmark($this->user, ['title' => 'Octane', 'summary' => $summary], ['php']);

    MarklyServer::actingAs($this->user)->tool(GetBookmark::class, ['id' => $bookmark->id])
        ->assertOk()
        ->assertSee("[#{$bookmark->id}] Octane")
        ->assertSee('Tags: php')
        ->assertSee(trim($summary));
});

test('another user\'s bookmark reads as not found', function () {
    $theirs = savedBookmark(User::factory()->create(), ['title' => 'Private']);

    MarklyServer::actingAs($this->user)->tool(GetBookmark::class, ['id' => $theirs->id])
        ->assertHasErrors(["No bookmark #{$theirs->id}."]);
});

test('list-tags counts bookmarks per tag', function () {
    savedBookmark($this->user, [], ['php']);
    savedBookmark($this->user, [], ['php', 'rust']);
    savedBookmark(User::factory()->create(), [], ['php']);

    MarklyServer::actingAs($this->user)->tool(ListTags::class)
        ->assertOk()
        ->assertSee('php (2), rust (1)');
});

// Over HTTP, with a personal access token

test('the endpoint refuses a request without a token', function () {
    mcpCall('tools/list')->assertUnauthorized();
});

test('the endpoint refuses a session cookie', function () {
    $this->actingAs($this->user, 'web');

    mcpCall('tools/list')->assertUnauthorized();
});

test('a token lists the three read-only tools and runs one', function () {
    savedBookmark($this->user, ['title' => 'Octane in production']);
    $token = $this->user->createToken('Claude Code')->plainTextToken;

    $tools = mcpCall('tools/list', [], $token)->assertOk()->json('result.tools');
    expect(collect($tools)->pluck('name')->sort()->values()->all())
        ->toBe(['get-bookmark', 'list-tags', 'search-bookmarks'])
        ->and(collect($tools)->every(fn ($tool) => $tool['annotations']['readOnlyHint'] ?? false))->toBeTrue();

    mcpCall('tools/call', ['name' => 'search-bookmarks', 'arguments' => ['query' => 'octane']], $token)
        ->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertSee('Octane in production');

    expect($this->user->tokens()->first()->last_used_at)->not->toBeNull();
});

test('a deleted token stops working', function () {
    $created = $this->user->createToken('laptop');
    $created->accessToken->delete();

    mcpCall('tools/list', [], $created->plainTextToken)->assertUnauthorized();
});

// Managing tokens

test('a user creates a token and sees the plain text once', function () {
    $response = $this->actingAs($this->user)->postJson('/api/tokens', ['name' => 'Claude Code'])
        ->assertCreated()
        ->assertJsonPath('name', 'Claude Code');

    $plain = $response->json('plainTextToken');
    expect($plain)->toContain('|');

    $this->actingAs($this->user)->getJson('/api/tokens')
        ->assertOk()
        ->assertJsonCount(1)
        ->assertJsonPath('0.name', 'Claude Code')
        ->assertJsonMissingPath('0.plainTextToken')
        ->assertDontSee(explode('|', $plain)[1]);
});

test('a user deletes only their own tokens', function () {
    $mine = $this->user->createToken('mine')->accessToken;
    $theirs = User::factory()->create()->createToken('theirs')->accessToken;

    $this->actingAs($this->user)->deleteJson("/api/tokens/{$theirs->id}")->assertNotFound();
    $this->actingAs($this->user)->deleteJson("/api/tokens/{$mine->id}")->assertNoContent();

    expect($this->user->tokens()->count())->toBe(0)
        ->and($theirs->fresh())->not->toBeNull();
});

test('a user keeps at most ten tokens', function () {
    foreach (range(1, 10) as $i) {
        $this->user->createToken("t{$i}");
    }

    $this->actingAs($this->user)->postJson('/api/tokens', ['name' => 'one more'])->assertUnprocessable();
});

test('guests cannot manage tokens', function () {
    $this->getJson('/api/tokens')->assertUnauthorized();
});
