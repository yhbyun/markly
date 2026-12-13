<?php

namespace Tests\Feature;

use App\Models\Bookmark;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ShareTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake();
        $this->owner = User::factory()->create(['name' => '공유자']);
    }

    private function publish(Bookmark $bookmark, bool $public = true): string
    {
        return (string) $this->actingAs($this->owner)
            ->patchJson("/api/bookmarks/{$bookmark->id}", ['isPublic' => $public])
            ->assertOk()
            ->json('shareUrl');
    }

    public function test_a_public_bookmark_is_visible_to_anyone_with_the_link(): void
    {
        $bookmark = Bookmark::factory()->for($this->owner)->create(['title' => '공개 글']);
        $shareUrl = $this->publish($bookmark);
        $this->assertMatchesRegularExpression('#^/s/[A-Za-z0-9]{22}$#', $shareUrl);

        auth()->logout();
        $this->get($shareUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('SharedBookmark')
            ->where('bookmark.title', '공개 글')
            ->where('owner.name', '공유자')
            ->missing('bookmark.id')
            ->missing('bookmark.shareUrl')
            ->missing('bookmark.isFavorite'));
    }

    public function test_making_it_private_kills_the_link_and_the_screenshot_url(): void
    {
        Storage::put('thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg', "\xFF\xD8\xFF");
        $bookmark = Bookmark::factory()->for($this->owner)->create(['thumbnail_path' => 'thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg']);
        $shareUrl = $this->publish($bookmark);

        $this->assertNull($this->publish($bookmark, false) ?: null);

        $this->get($shareUrl)->assertNotFound()->assertInertia(fn (Assert $page) => $page
            ->component('Error')
            ->where('error.status', 404));
        $this->get('/thumbnails/AAAAAAAAAAAAAAAAAAAAAA.jpg')->assertNotFound();
        Storage::assertExists($bookmark->fresh()->thumbnail_path);
    }

    public function test_sharing_again_gives_a_new_link_and_saving_again_keeps_it(): void
    {
        $bookmark = Bookmark::factory()->for($this->owner)->create();

        $first = $this->publish($bookmark);
        $this->assertSame($first, $this->publish($bookmark), 'publishing twice keeps the link');

        $this->publish($bookmark, false);
        $second = $this->publish($bookmark);

        $this->assertNotSame($first, $second);
        $this->get($first)->assertNotFound();
        $this->get($second)->assertOk();
    }

    public function test_new_bookmarks_are_private(): void
    {
        $this->actingAs($this->owner)
            ->postJson('/api/bookmarks', ['url' => 'https://example.com', 'title' => 'x', 'isPublic' => true])
            ->assertJson(['isPublic' => false, 'shareUrl' => null]);
    }

    public function test_unknown_tokens_get_the_error_page(): void
    {
        $this->get('/s/'.str_repeat('a', 22))->assertNotFound()->assertInertia(fn (Assert $page) => $page->component('Error'));
    }
}
