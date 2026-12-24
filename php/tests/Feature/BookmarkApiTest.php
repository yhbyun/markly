<?php

use App\Models\Bookmark;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

test('guests get 401 from the api', function () {
    auth()->logout();

    $this->getJson('/api/bookmarks')->assertUnauthorized();
});

test('creating a bookmark returns the frontend shape', function () {
    $this->postJson('/api/bookmarks', [
        'url' => 'https://laravel.com/docs',
        'title' => 'Laravel docs',
        'faviconUrl' => 'https://laravel.com/favicon.ico',
        'tags' => [' PHP ', 'laravel', 'php', ''],
        'isFavorite' => true,
    ])
        ->assertCreated()
        ->assertJson([
            'url' => 'https://laravel.com/docs',
            'title' => 'Laravel docs',
            'faviconUrl' => 'https://laravel.com/favicon.ico',
            'tags' => ['php', 'laravel'],
            'isFavorite' => true,
            'isPublic' => false,
            'shareUrl' => null,
            'thumbnailStatus' => 'pending', // a screenshot is queued (part 5)
        ])
        ->assertJsonStructure(['id', 'description', 'thumbnailUrl', 'createdAt', 'updatedAt']);
});

test('validation messages are korean', function () {
    $this->postJson('/api/bookmarks', ['url' => 'ftp://example.com', 'tags' => array_map(fn ($i) => "tag{$i}", range(1, 11))])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'url' => 'http(s) URL을 입력해주세요',
            'tags' => '태그는 최대 10개까지 추가할 수 있습니다',
        ]);
});

test('listing is newest first and filters by tag and favorite', function () {
    $old = Bookmark::factory()->for($this->user)->create(['created_at' => now()->subDay()]);
    $new = Bookmark::factory()->for($this->user)->favorite()->create();
    Bookmark::factory()->create();
    // someone else's
    $old->tags()->attach(Tag::factory()->for($this->user)->create(['name' => 'php']));

    $this->getJson('/api/bookmarks')
        ->assertJsonPath('total', 2)
        ->assertJsonPath('items.0.id', $new->id)
        ->assertJsonPath('items.1.id', $old->id);

    $this->getJson('/api/bookmarks?tag=PHP')->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $old->id);
    $this->getJson('/api/bookmarks?favorite=1')->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $new->id);
});

test('pages follow the cursor and ignore deletes in between', function () {
    $bookmarks = Bookmark::factory()->for($this->user)->count(5)->create(['created_at' => now()]);
    $newestFirst = $bookmarks->sortByDesc('id')->pluck('id')->values();

    $first = $this->getJson('/api/bookmarks?limit=2')->assertJsonPath('total', 5);
    expect(array_column($first->json('items'), 'id'))->toBe($newestFirst->take(2)->all());

    // Deleting a loaded item would shift an offset by one; a cursor doesn't move.
    $this->deleteJson('/api/bookmarks/'.$newestFirst[0]);

    $second = $this->getJson('/api/bookmarks?limit=2&cursor='.$first->json('nextCursor'));
    expect(array_column($second->json('items'), 'id'))->toBe($newestFirst->slice(2, 2)->values()->all());

    $last = $this->getJson('/api/bookmarks?limit=2&cursor='.$second->json('nextCursor'));
    expect(array_column($last->json('items'), 'id'))->toBe([$newestFirst[4]]);
    $last->assertJsonPath('nextCursor', null);
});

test('search matches title description and url literally', function () {
    $title = Bookmark::factory()->for($this->user)->create(['title' => 'Eloquent tips', 'description' => null]);
    $description = Bookmark::factory()->for($this->user)->create(['title' => 'x', 'description' => 'about ELOQUENT']);
    $url = Bookmark::factory()->for($this->user)->create(['title' => 'y', 'url' => 'https://eloquent.example.com']);
    $percent = Bookmark::factory()->for($this->user)->create(['title' => '100% coverage']);
    Bookmark::factory()->for($this->user)->create(['title' => '100 coverage', 'description' => null]);
    Bookmark::factory()->create(['title' => 'Eloquent elsewhere']);

    // someone else's
    $ids = fn (string $q) => collect($this->getJson('/api/bookmarks?q='.urlencode($q))->json('items'))->pluck('id')->sort()->values()->all();

    expect($ids('eloquent'))->toBe([$title->id, $description->id, $url->id]);
    expect($ids('100%'))->toBe([$percent->id]);
    expect($ids('_'))->toBe([]);
});

test('updating changes only the fields sent', function () {
    $bookmark = Bookmark::factory()->for($this->user)->create(['title' => 'Old', 'description' => 'Keep me']);

    $this->patchJson("/api/bookmarks/{$bookmark->id}", ['title' => 'New', 'tags' => ['go']])
        ->assertOk()
        ->assertJson(['title' => 'New', 'description' => 'Keep me', 'tags' => ['go']]);

    $this->patchJson("/api/bookmarks/{$bookmark->id}", ['description' => null])
        ->assertJson(['title' => 'New', 'description' => null]);

    $this->patchJson("/api/bookmarks/{$bookmark->id}", ['title' => ''])
        ->assertJsonValidationErrors(['title' => '제목을 입력해주세요']);
});

test('tags nobody uses any more are deleted', function () {
    $bookmark = Bookmark::factory()->for($this->user)->create();
    $this->patchJson("/api/bookmarks/{$bookmark->id}", ['tags' => ['a', 'b']]);

    $this->patchJson("/api/bookmarks/{$bookmark->id}", ['tags' => ['b']]);
    expect($this->user->tags()->pluck('name')->all())->toBe(['b']);

    $this->deleteJson("/api/bookmarks/{$bookmark->id}")->assertNoContent();
    $this->assertDatabaseCount('tags', 0);
});

test('favorite toggles', function () {
    $bookmark = Bookmark::factory()->for($this->user)->create();

    $this->postJson("/api/bookmarks/{$bookmark->id}/favorite")->assertJsonPath('isFavorite', true);
    $this->postJson("/api/bookmarks/{$bookmark->id}/favorite")->assertJsonPath('isFavorite', false);
});

test('someone elses bookmark looks like a missing one', function () {
    $theirs = Bookmark::factory()->create();

    foreach (["/api/bookmarks/{$theirs->id}", '/api/bookmarks/999999'] as $url) {
        $this->getJson($url)->assertNotFound()->assertJson(['message' => '북마크를 찾을 수 없습니다']);
    }

    $this->patchJson("/api/bookmarks/{$theirs->id}", ['title' => 'Mine now'])->assertNotFound();
    $this->deleteJson("/api/bookmarks/{$theirs->id}")->assertNotFound();
    $this->assertModelExists($theirs);
});

test('tags come with counts most used first', function () {
    [$a, $b] = Bookmark::factory()->for($this->user)->count(2)->create();
    $this->patchJson("/api/bookmarks/{$a->id}", ['tags' => ['php', 'go']]);
    $this->patchJson("/api/bookmarks/{$b->id}", ['tags' => ['php']]);

    $this->getJson('/api/tags')->assertExactJson([
        ['name' => 'php', 'count' => 2],
        ['name' => 'go', 'count' => 1],
    ]);
});
