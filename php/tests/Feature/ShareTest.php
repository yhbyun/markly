<?php

use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake();
    $this->owner = User::factory()->create(['name' => '공유자']);
});

function publish(Bookmark $bookmark, bool $public = true): string
{
    return (string) test()->actingAs(test()->owner)
        ->patchJson("/api/bookmarks/{$bookmark->id}", ['isPublic' => $public])
        ->assertOk()
        ->json('shareUrl');
}

test('a public bookmark is visible to anyone with the link', function () {
    $bookmark = Bookmark::factory()->for($this->owner)->create(['title' => '공개 글']);
    $shareUrl = publish($bookmark);
    expect($shareUrl)->toMatch('#^/s/[A-Za-z0-9]{22}$#');

    auth()->logout();
    $this->get($shareUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('SharedBookmark')
        ->where('bookmark.title', '공개 글')
        ->where('owner.name', '공유자')
        ->missing('bookmark.id')
        ->missing('bookmark.shareUrl')
        ->missing('bookmark.isFavorite'));
});

test('making it private kills the link and the screenshot url', function () {
    Storage::put('thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg', "\xFF\xD8\xFF");
    $bookmark = Bookmark::factory()->for($this->owner)->create(['thumbnail_path' => 'thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg']);
    $shareUrl = publish($bookmark);

    expect(publish($bookmark, false) ?: null)->toBeNull();

    $this->get($shareUrl)->assertNotFound()->assertInertia(fn (Assert $page) => $page
        ->component('Error')
        ->where('error.status', 404));
    $this->get('/thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg')->assertNotFound();
    Storage::assertExists($bookmark->fresh()->thumbnail_path);
});

test('sharing again gives a new link and saving again keeps it', function () {
    $bookmark = Bookmark::factory()->for($this->owner)->create();

    $first = publish($bookmark);
    expect(publish($bookmark))->toBe($first, 'publishing twice keeps the link');

    publish($bookmark, false);
    $second = publish($bookmark);

    $this->assertNotSame($first, $second);
    $this->get($first)->assertNotFound();
    $this->get($second)->assertOk();
});

test('new bookmarks are private', function () {
    $this->actingAs($this->owner)
        ->postJson('/api/bookmarks', ['url' => 'https://example.com', 'title' => 'x', 'isPublic' => true])
        ->assertJson(['isPublic' => false, 'shareUrl' => null]);
});

test('unknown tokens get the error page', function () {
    $this->get('/s/'.str_repeat('a', 22))->assertNotFound()->assertInertia(fn (Assert $page) => $page->component('Error'));
});
