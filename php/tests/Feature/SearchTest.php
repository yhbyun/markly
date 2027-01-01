<?php

use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Scout\Jobs\MakeSearchable;
use Laravel\Scout\Jobs\RemoveFromSearch;

// phpunit.xml runs Scout on the collection engine: it searches the test database, so no
// Meilisearch is needed here. Typo tolerance and ranking only show up on the real engine.
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

test('search reads the summary too', function () {
    $bookmark = Bookmark::factory()->for($this->user)->create(['title' => 'x', 'description' => null]);
    $bookmark->forceFill(['summary' => 'How Octane keeps the app in memory'])->save();

    $this->getJson('/api/bookmarks?q=octane')
        ->assertJsonPath('total', 1)
        ->assertJsonPath('items.0.id', $bookmark->id);
});

test('search pages go by page number', function () {
    Bookmark::factory()->for($this->user)->count(3)->create(['title' => 'Queues']);

    $first = $this->getJson('/api/bookmarks?q=queues&limit=2')
        ->assertJsonPath('total', 3)
        ->assertJsonPath('nextCursor', '2');
    expect($first->json('items'))->toHaveCount(2);

    $second = $this->getJson('/api/bookmarks?q=queues&limit=2&cursor=2')->assertJsonPath('nextCursor', null);
    expect($second->json('items'))->toHaveCount(1);

    $seen = [...array_column($first->json('items'), 'id'), ...array_column($second->json('items'), 'id')];
    expect($seen)->toHaveCount(3)->and(array_unique($seen))->toHaveCount(3);
});

test('search keeps the tag and favorite filters', function () {
    $tagged = Bookmark::factory()->for($this->user)->create(['title' => 'Horizon']);
    $favorite = Bookmark::factory()->for($this->user)->create(['title' => 'Horizon', 'is_favorite' => true]);
    $this->patchJson("/api/bookmarks/{$tagged->id}", ['tags' => ['queue']]);

    $this->getJson('/api/bookmarks?q=horizon&tag=QUEUE')
        ->assertJsonPath('total', 1)
        ->assertJsonPath('items.0.id', $tagged->id)
        ->assertJsonPath('items.0.tags', ['queue']);
    $this->getJson('/api/bookmarks?q=horizon&favorite=1')
        ->assertJsonPath('total', 1)
        ->assertJsonPath('items.0.id', $favorite->id);
    $this->getJson('/api/bookmarks?q=horizon&tag=nothing')->assertJsonPath('total', 0);
});

test('search never finds someone elses bookmarks', function () {
    Bookmark::factory()->create(['title' => 'Reverb']);
    $mine = Bookmark::factory()->for($this->user)->create(['title' => 'Reverb']);

    $this->getJson('/api/bookmarks?q=reverb')
        ->assertJsonPath('total', 1)
        ->assertJsonPath('items.0.id', $mine->id);
});

test('only text and filter changes reindex a bookmark', function () {
    $bookmark = Bookmark::factory()->for($this->user)->create();
    expect($bookmark->searchIndexShouldBeUpdated())->toBeTrue();

    $bookmark = $bookmark->fresh();
    $bookmark->forceFill(['thumbnail_status' => 'pending'])->save();
    expect($bookmark->searchIndexShouldBeUpdated())->toBeFalse();

    $bookmark->update(['title' => 'Renamed']);
    expect($bookmark->searchIndexShouldBeUpdated())->toBeTrue();

    $bookmark->forceFill(['summary' => 'New summary'])->save();
    expect($bookmark->searchIndexShouldBeUpdated())->toBeTrue();
});

test('the search document holds the owner but not private columns', function () {
    $bookmark = Bookmark::factory()->for($this->user)->create(['title' => 'Pint']);

    expect(array_keys($bookmark->toSearchableArray()))
        ->toBe(['id', 'user_id', 'title', 'description', 'summary', 'url', 'is_favorite']);
});

test('index writes wait for the queue worker', function () {
    Queue::fake();

    $id = $this->postJson('/api/bookmarks', ['url' => 'https://example.com/a', 'title' => 'Queued'])->json('id');
    Queue::assertPushed(MakeSearchable::class, fn ($job) => $job->models->first()->id === $id);

    $this->postJson("/api/bookmarks/{$id}/screenshot");
    Queue::assertPushed(MakeSearchable::class, 1);

    $this->deleteJson("/api/bookmarks/{$id}");
    Queue::assertPushed(RemoveFromSearch::class, 1);
});
