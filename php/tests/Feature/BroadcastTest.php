<?php

use App\Events\BookmarkDeleted;
use App\Events\BookmarkSaved;
use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
});

// Channel authorization. The null broadcaster used by the other tests never runs the channel
// callbacks, so these sign with a Reverb connection, as the app does. Channels belong to the
// broadcaster that was the default when routes/channels.php ran, so it runs again.

function useReverb(): void
{
    config([
        'broadcasting.default' => 'reverb',
        'broadcasting.connections.reverb.key' => 'test-key',
        'broadcasting.connections.reverb.secret' => 'test-secret',
        'broadcasting.connections.reverb.app_id' => 'test-app',
    ]);
    require base_path('routes/channels.php');
}

test('a user may listen on their own channel', function () {
    useReverb();

    $this->actingAs($this->user)
        ->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-users.{$this->user->id}"])
        ->assertOk()
        ->assertJsonStructure(['auth']);
});

test("a user may not listen on someone else's channel", function () {
    useReverb();
    $other = User::factory()->create();

    $this->actingAs($this->user)
        ->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-users.{$other->id}"])
        ->assertForbidden();
});

test('a guest may not listen on any user channel', function () {
    useReverb();

    $this->post('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-users.{$this->user->id}"])
        ->assertForbidden();
});

// What the events send

test('the events go to the owner\'s channel with the bookmark id only', function () {
    $saved = new BookmarkSaved(7, $this->user->id);
    $deleted = new BookmarkDeleted(7, $this->user->id, 'thumbnails/abc.jpg');

    foreach ([$saved, $deleted] as $event) {
        expect($event->broadcastOn()->name)->toBe("private-users.{$this->user->id}")
            ->and($event->broadcastWith())->toBe(['id' => 7]);
    }
    expect($saved->broadcastAs())->toBe('BookmarkSaved')
        ->and($deleted->broadcastAs())->toBe('BookmarkDeleted');
});

// Which requests broadcast, and to whom

test('adding a bookmark tells the other tabs but not the one that added it', function () {
    Event::fake([BookmarkSaved::class]);
    $this->actingAs($this->user);

    $id = $this->postJson('/api/bookmarks', ['url' => 'https://example.com/a', 'title' => 'A'], ['X-Socket-ID' => '1234.5678'])
        ->assertCreated()
        ->json('id');

    Event::assertDispatched(BookmarkSaved::class, fn (BookmarkSaved $e) => $e->bookmarkId === $id
        && $e->userId === $this->user->id
        && $e->socket === '1234.5678');
});

test('editing, starring and dismissing suggestions broadcast BookmarkSaved', function () {
    Event::fake([BookmarkSaved::class]);
    $this->actingAs($this->user);
    $bookmark = Bookmark::factory()->for($this->user)->create();

    $this->patchJson("/api/bookmarks/{$bookmark->id}", ['title' => 'Renamed'])->assertOk();
    $this->postJson("/api/bookmarks/{$bookmark->id}/favorite")->assertOk();
    $this->deleteJson("/api/bookmarks/{$bookmark->id}/suggested-tags")->assertOk();

    Event::assertDispatchedTimes(BookmarkSaved::class, 3);
});

test('deleting a bookmark broadcasts BookmarkDeleted to the other tabs', function () {
    Event::fake([BookmarkDeleted::class]);
    $this->actingAs($this->user);
    $bookmark = Bookmark::factory()->for($this->user)->create();

    $this->deleteJson("/api/bookmarks/{$bookmark->id}", [], ['X-Socket-ID' => '1234.5678'])->assertNoContent();

    Event::assertDispatched(BookmarkDeleted::class, fn (BookmarkDeleted $e) => $e->bookmarkId === $bookmark->id
        && $e->socket === '1234.5678');
});

test('without a socket id every tab hears about the change', function () {
    Event::fake([BookmarkSaved::class]);
    $this->actingAs($this->user);

    $this->postJson('/api/bookmarks', ['url' => 'https://example.com/a', 'title' => 'A'])->assertCreated();

    Event::assertDispatched(BookmarkSaved::class, fn (BookmarkSaved $e) => $e->socket === null);
});

test('a request that fails changes nothing and broadcasts nothing', function () {
    Event::fake([BookmarkSaved::class]);
    $this->actingAs($this->user);
    $other = Bookmark::factory()->for(User::factory())->create();

    $this->patchJson("/api/bookmarks/{$other->id}", ['title' => 'Mine now'])->assertNotFound();

    Event::assertNotDispatched(BookmarkSaved::class);
});

test('a rolled back save broadcasts nothing', function () {
    Queue::fake();

    rescue(fn () => DB::transaction(function () {
        broadcast(new BookmarkSaved(1, $this->user->id))->toOthers();
        throw new RuntimeException('roll back');
    }), report: false);

    Queue::assertNotPushed(BroadcastEvent::class);
});

test('the broadcast goes out from a queue of its own', function () {
    Queue::fake();
    $this->actingAs($this->user);

    $id = $this->postJson('/api/bookmarks', ['url' => 'https://example.com/a', 'title' => 'A'])->assertCreated()->json('id');
    $this->deleteJson("/api/bookmarks/{$id}")->assertNoContent();

    Queue::assertPushedOn('broadcasts', BroadcastEvent::class, fn (BroadcastEvent $job) => $job->event instanceof BookmarkSaved);
    Queue::assertPushedOn('broadcasts', BroadcastEvent::class, fn (BroadcastEvent $job) => $job->event instanceof BookmarkDeleted);
});
