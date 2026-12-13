<?php

namespace Tests\Feature;

use App\Models\Bookmark;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_bookmark_belongs_to_many_tags_and_back(): void
    {
        $user = User::factory()->create();
        $bookmark = Bookmark::factory()->for($user)->create();
        $tags = Tag::factory()->count(2)->for($user)->create();

        $bookmark->tags()->attach($tags);

        $this->assertCount(2, $bookmark->tags);
        $this->assertTrue($tags[0]->bookmarks->first()->is($bookmark));
    }

    public function test_tag_names_are_unique_per_user(): void
    {
        $user = User::factory()->create();
        $user->tags()->create(['name' => 'php']);

        // Another user may use the same name.
        User::factory()->create()->tags()->create(['name' => 'php']);

        $this->expectException(UniqueConstraintViolationException::class);
        $user->tags()->create(['name' => 'php']);
    }

    public function test_deleting_a_user_deletes_their_bookmarks_tags_and_links(): void
    {
        $user = User::factory()->create();
        $bookmark = Bookmark::factory()->for($user)->create();
        $bookmark->tags()->attach(Tag::factory()->for($user)->create());

        $user->delete();

        $this->assertDatabaseCount('bookmarks', 0);
        $this->assertDatabaseCount('tags', 0);
        $this->assertDatabaseCount('bookmark_tag', 0);
    }

    public function test_a_google_only_user_has_no_password(): void
    {
        $user = User::factory()->create(['password' => null, 'google_id' => '1234']);

        $this->assertNull($user->fresh()->password);
    }
}
