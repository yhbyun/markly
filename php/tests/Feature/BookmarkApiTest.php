<?php

namespace Tests\Feature;

use App\Models\Bookmark;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookmarkApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    public function test_guests_get_401_from_the_api(): void
    {
        auth()->logout();

        $this->getJson('/api/bookmarks')->assertUnauthorized();
    }

    public function test_creating_a_bookmark_returns_the_frontend_shape(): void
    {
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
                'thumbnailStatus' => 'none',
            ])
            ->assertJsonStructure(['id', 'description', 'thumbnailUrl', 'createdAt', 'updatedAt']);
    }

    public function test_a_missing_title_falls_back_to_the_url_for_now(): void
    {
        $this->postJson('/api/bookmarks', ['url' => 'https://example.com'])
            ->assertCreated()
            ->assertJsonPath('title', 'https://example.com');
    }

    public function test_validation_messages_are_korean(): void
    {
        $this->postJson('/api/bookmarks', ['url' => 'ftp://example.com', 'tags' => array_map(fn ($i) => "tag{$i}", range(1, 11))])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'url' => 'http(s) URL을 입력해주세요',
                'tags' => '태그는 최대 10개까지 추가할 수 있습니다',
            ]);
    }

    public function test_listing_is_newest_first_and_filters_by_tag_and_favorite(): void
    {
        $old = Bookmark::factory()->for($this->user)->create(['created_at' => now()->subDay()]);
        $new = Bookmark::factory()->for($this->user)->favorite()->create();
        Bookmark::factory()->create(); // someone else's
        $old->tags()->attach(Tag::factory()->for($this->user)->create(['name' => 'php']));

        $this->getJson('/api/bookmarks')
            ->assertJsonPath('total', 2)
            ->assertJsonPath('items.0.id', $new->id)
            ->assertJsonPath('items.1.id', $old->id);

        $this->getJson('/api/bookmarks?tag=PHP')->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $old->id);
        $this->getJson('/api/bookmarks?favorite=1')->assertJsonPath('total', 1)->assertJsonPath('items.0.id', $new->id);
    }

    public function test_offset_wins_over_page(): void
    {
        Bookmark::factory()->for($this->user)->count(5)->create();

        $this->getJson('/api/bookmarks?limit=2&page=2')->assertJsonPath('offset', 2)->assertJsonCount(2, 'items');
        $this->getJson('/api/bookmarks?limit=2&page=2&offset=4')->assertJsonPath('offset', 4)->assertJsonCount(1, 'items');
    }

    public function test_updating_changes_only_the_fields_sent(): void
    {
        $bookmark = Bookmark::factory()->for($this->user)->create(['title' => 'Old', 'description' => 'Keep me']);

        $this->patchJson("/api/bookmarks/{$bookmark->id}", ['title' => 'New', 'tags' => ['go']])
            ->assertOk()
            ->assertJson(['title' => 'New', 'description' => 'Keep me', 'tags' => ['go']]);

        $this->patchJson("/api/bookmarks/{$bookmark->id}", ['description' => null])
            ->assertJson(['title' => 'New', 'description' => null]);

        $this->patchJson("/api/bookmarks/{$bookmark->id}", ['title' => ''])
            ->assertJsonValidationErrors(['title' => '제목을 입력해주세요']);
    }

    public function test_tags_nobody_uses_any_more_are_deleted(): void
    {
        $bookmark = Bookmark::factory()->for($this->user)->create();
        $this->patchJson("/api/bookmarks/{$bookmark->id}", ['tags' => ['a', 'b']]);

        $this->patchJson("/api/bookmarks/{$bookmark->id}", ['tags' => ['b']]);
        $this->assertSame(['b'], $this->user->tags()->pluck('name')->all());

        $this->deleteJson("/api/bookmarks/{$bookmark->id}")->assertNoContent();
        $this->assertDatabaseCount('tags', 0);
    }

    public function test_favorite_toggles(): void
    {
        $bookmark = Bookmark::factory()->for($this->user)->create();

        $this->postJson("/api/bookmarks/{$bookmark->id}/favorite")->assertJsonPath('isFavorite', true);
        $this->postJson("/api/bookmarks/{$bookmark->id}/favorite")->assertJsonPath('isFavorite', false);
    }

    public function test_someone_elses_bookmark_looks_like_a_missing_one(): void
    {
        $theirs = Bookmark::factory()->create();

        foreach (["/api/bookmarks/{$theirs->id}", '/api/bookmarks/999999'] as $url) {
            $this->getJson($url)->assertNotFound()->assertJson(['message' => '북마크를 찾을 수 없습니다']);
        }

        $this->patchJson("/api/bookmarks/{$theirs->id}", ['title' => 'Mine now'])->assertNotFound();
        $this->deleteJson("/api/bookmarks/{$theirs->id}")->assertNotFound();
        $this->assertModelExists($theirs);
    }

    public function test_tags_come_with_counts_most_used_first(): void
    {
        [$a, $b] = Bookmark::factory()->for($this->user)->count(2)->create();
        $this->patchJson("/api/bookmarks/{$a->id}", ['tags' => ['php', 'go']]);
        $this->patchJson("/api/bookmarks/{$b->id}", ['tags' => ['php']]);

        $this->getJson('/api/tags')->assertExactJson([
            ['name' => 'php', 'count' => 2],
            ['name' => 'go', 'count' => 1],
        ]);
    }
}
