<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * One user story end to end, with every outside dependency faked: the page (Http),
 * the browser and proxy (Process), the disk (Storage). The queue runs the job inline.
 */
class FullFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_sign_up_save_a_page_get_its_screenshot_and_share_it(): void
    {
        config(['queue.default' => 'sync', 'markly.screenshot.chromium_path' => PHP_BINARY]);
        Storage::fake();
        ScreenshotTakerTest::fakeBrowser();
        Http::fake(['example.com/*' => Http::response(
            '<title>Example article</title><meta name="description" content="Worth keeping">',
            200,
            ['Content-Type' => 'text/html'],
        )]);

        $this->post('/signup', ['email' => 'reader@example.com', 'password' => 'long-enough', 'name' => '독자'])
            ->assertRedirect('/');

        $bookmark = $this->postJson('/api/bookmarks', ['url' => 'https://example.com/article', 'tags' => ['read']])
            ->assertCreated()
            ->assertJson(['title' => 'Example article', 'description' => 'Worth keeping'])
            ->json();

        // The job already ran (sync queue): the card has its picture.
        $card = $this->getJson("/api/bookmarks/{$bookmark['id']}")->assertJsonPath('thumbnailStatus', 'ready')->json();
        $this->get($card['thumbnailUrl'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $shareUrl = $this->patchJson("/api/bookmarks/{$bookmark['id']}", ['isPublic' => true])->json('shareUrl');
        $this->post('/logout');

        $this->get($shareUrl)->assertInertia(fn (Assert $page) => $page
            ->component('SharedBookmark')
            ->where('bookmark.title', 'Example article')
            ->where('bookmark.thumbnailUrl', $card['thumbnailUrl'])
            ->where('bookmark.tags', ['read'])
            ->where('owner.name', '독자'));
    }
}
