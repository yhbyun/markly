<?php

use App\Models\Bookmark;
use App\Models\User;
use App\Notifications\WeeklyDigest;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function savedDaysAgo(User $user, int $days, array $attributes = []): Bookmark
{
    return Bookmark::factory()->for($user)->create([...$attributes, 'created_at' => now()->subDays($days)]);
}

test('the command queues a digest only for users who saved something this week and want one', function () {
    Notification::fake();
    $active = User::factory()->create();
    $idle = User::factory()->create();
    $optedOut = User::factory()->create(['weekly_digest' => false]);
    savedDaysAgo($active, 2);
    savedDaysAgo($idle, 10);
    savedDaysAgo($optedOut, 1);

    $this->artisan('markly:send-digests')->expectsOutput('Queued 1 digest(s).')->assertSuccessful();

    Notification::assertSentTo($active, WeeklyDigest::class);
    Notification::assertNotSentTo([$idle, $optedOut], WeeklyDigest::class);
    Notification::assertCount(1);
});

test('the digest is queued and goes by mail', function () {
    $notification = new WeeklyDigest(now()->subWeek());

    expect($notification)->toBeInstanceOf(ShouldQueue::class)
        ->and($notification->via(User::factory()->create()))->toBe(['mail']);
});

test('the mail lists this week\'s bookmarks, newest first, with their summaries', function () {
    $user = User::factory()->create();
    savedDaysAgo($user, 9, ['title' => 'Old post']);
    savedDaysAgo($user, 3, ['title' => 'Queues', 'url' => 'https://laravel.com/docs/queues', 'summary' => '큐 문서']);
    savedDaysAgo($user, 1, ['title' => 'Octane', 'url' => 'https://laravel.com/docs/octane']);

    $mail = (new WeeklyDigest(now()->subWeek()))->toMail($user);
    $html = (string) $mail->render();

    expect($mail->subject)->toBe('이번 주에 저장한 북마크 2개')
        ->and($mail->introLines[0])->toContain('[Octane](https://laravel.com/docs/octane)')
        ->and($mail->introLines[1])->toContain('[Queues](https://laravel.com/docs/queues)')
        ->and($mail->introLines[2])->toBe('큐 문서')
        ->and($html)->not->toContain('Old post')
        ->and($mail->actionUrl)->toBe(url('/'))
        ->and($html)->toContain(e(WeeklyDigest::unsubscribeUrl($user)));
});

test('the mail shows ten bookmarks and counts the rest', function () {
    $user = User::factory()->create();
    foreach (range(1, 12) as $i) {
        savedDaysAgo($user, 1);
    }

    $mail = (new WeeklyDigest(now()->subWeek()))->toMail($user);

    expect($mail->subject)->toBe('이번 주에 저장한 북마크 12개')
        ->and($mail->introLines)->toHaveCount(11)
        ->and(collect($mail->introLines)->last())->toBe('외 2개는 Markly에서 볼 수 있어요.');
});

test('the digest runs on Monday at 00:00 UTC', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command, 'markly:send-digests'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 0 * * 1')
        ->and($event->timezone ?? config('app.timezone'))->toBe('UTC');
});

test('the user menu switch turns the digest off and on', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->patchJson('/api/digest', ['enabled' => false])
        ->assertOk()->assertExactJson(['weeklyDigest' => false]);
    expect($user->fresh()->weekly_digest)->toBeFalse();

    $this->actingAs($user)->patchJson('/api/digest', ['enabled' => true])->assertExactJson(['weeklyDigest' => true]);
    $this->actingAs($user)->patchJson('/api/digest', [])->assertUnprocessable();
    $this->actingAs($user)->patchJson('/api/digest', ['enabled' => 'sometimes'])->assertUnprocessable();
});

test('the switch needs a signed-in user', function () {
    $this->patchJson('/api/digest', ['enabled' => false])->assertUnauthorized();
});

test('the signed link asks first and the button unsubscribes, signed out', function () {
    $user = User::factory()->create();
    $url = WeeklyDigest::unsubscribeUrl($user);

    $this->get($url)->assertOk()->assertInertia(fn ($page) => $page
        ->component('Unsubscribe')
        ->where('email', $user->email)
        ->where('unsubscribed', false));
    expect($user->fresh()->weekly_digest)->toBeTrue();

    $this->postJson($url)->assertNoContent();
    expect($user->fresh()->weekly_digest)->toBeFalse();
    $this->get($url)->assertInertia(fn ($page) => $page->where('unsubscribed', true));
});

test('a link without a valid signature, or for another user, is refused', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $url = WeeklyDigest::unsubscribeUrl($user);

    $this->get(route('digest.unsubscribe', ['user' => $user->id]))->assertForbidden();
    $this->postJson(str_replace("/unsubscribe/{$user->id}?", "/unsubscribe/{$other->id}?", $url))->assertForbidden();
    $this->postJson($url.'x')->assertForbidden();

    expect($other->fresh()->weekly_digest)->toBeTrue()
        ->and($user->fresh()->weekly_digest)->toBeTrue();
});

test('the shared user props carry the digest setting', function () {
    $user = User::factory()->create(['weekly_digest' => false]);

    $this->actingAs($user)->get('/')->assertInertia(fn ($page) => $page->where('auth.user.weeklyDigest', false));
});
