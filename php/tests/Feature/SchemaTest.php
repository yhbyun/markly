<?php

use App\Models\Bookmark;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a bookmark belongs to many tags and back', function () {
    $user = User::factory()->create();
    $bookmark = Bookmark::factory()->for($user)->create();
    $tags = Tag::factory()->count(2)->for($user)->create();

    $bookmark->tags()->attach($tags);

    expect($bookmark->tags)->toHaveCount(2);
    expect($tags[0]->bookmarks->first()->is($bookmark))->toBeTrue();
});

test('tag names are unique per user', function () {
    $user = User::factory()->create();
    $user->tags()->create(['name' => 'php']);

    // Another user may use the same name.
    User::factory()->create()->tags()->create(['name' => 'php']);

    expect(fn () => $user->tags()->create(['name' => 'php']))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('deleting a user deletes their bookmarks tags and links', function () {
    $user = User::factory()->create();
    $bookmark = Bookmark::factory()->for($user)->create();
    $bookmark->tags()->attach(Tag::factory()->for($user)->create());

    $user->delete();

    $this->assertDatabaseCount('bookmarks', 0);
    $this->assertDatabaseCount('tags', 0);
    $this->assertDatabaseCount('bookmark_tag', 0);
});

test('a google only user has no password', function () {
    $user = User::factory()->create(['password' => null, 'google_id' => '1234']);

    expect($user->fresh()->password)->toBeNull();
});
