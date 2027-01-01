<?php

use App\Models\Bookmark;
use App\Models\User;
use App\Notifications\WeeklyDigest;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Channels\SlackWebhookChannel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

const WEBHOOK = 'https://hooks.slack.com/services/T000/B000/secret';

function slackUser(): User
{
    $user = User::factory()->create();
    $user->forceFill(['slack_webhook_url' => WEBHOOK])->save();

    return $user;
}

/**
 * The webhook channel posts with its own Guzzle client, not the Http facade, so Http::fake() doesn't
 * see it. A client with canned responses stands in, and $sent collects what was posted.
 *
 * @param  list<Response>  $responses
 */
function fakeSlack(array &$sent, array $responses = [new Response(200, [], 'ok')]): void
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));
    app()->instance(SlackWebhookChannel::class, new SlackWebhookChannel(new Client(['handler' => $stack])));
}

test('a user saves a webhook, which is stored encrypted and never sent back', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->putJson('/api/slack', ['webhook_url' => WEBHOOK])
        ->assertOk()->assertExactJson(['slackConnected' => true]);

    $stored = DB::table('users')->where('id', $user->id)->value('slack_webhook_url');
    expect($stored)->not->toContain('hooks.slack.com')
        ->and($user->fresh()->slack_webhook_url)->toBe(WEBHOOK)
        ->and($user->fresh()->summary()['slackConnected'])->toBeTrue()
        ->and($user->fresh()->toJson())->not->toContain('hooks.slack.com');
});

test('only Slack webhook URLs are accepted', function (string $url) {
    $this->actingAs(User::factory()->create())->putJson('/api/slack', ['webhook_url' => $url])
        ->assertUnprocessable()->assertJsonValidationErrors('webhook_url');
})->with([
    'another host' => 'https://example.com/services/T000/B000/x',
    'a local address' => 'http://127.0.0.1:8000/api/bookmarks',
    'plain http' => 'http://hooks.slack.com/services/T000/B000/x',
    'a lookalike host' => 'https://hooks.slack.com.evil.test/services/x',
    'not a url' => 'hooks.slack.com/services/x',
]);

test('disconnecting forgets the webhook', function () {
    $user = slackUser();

    $this->actingAs($user)->deleteJson('/api/slack')->assertOk()->assertExactJson(['slackConnected' => false]);

    expect($user->fresh()->slack_webhook_url)->toBeNull();
});

test('the test message is posted to the user\'s webhook right away', function () {
    $sent = [];
    fakeSlack($sent);

    $this->actingAs(slackUser())->postJson('/api/slack/test')->assertNoContent();

    expect($sent)->toHaveCount(1)
        ->and((string) $sent[0]['request']->getUri())->toBe(WEBHOOK)
        ->and(json_decode((string) $sent[0]['request']->getBody(), true)['text'])
        ->toBe('Markly가 이 채널에 연결됐어요');
});

test('a webhook Slack refuses gives a 422 with a message', function () {
    $sent = [];
    fakeSlack($sent, [new Response(404, [], 'no_service')]);

    $this->actingAs(slackUser())->postJson('/api/slack/test')
        ->assertUnprocessable()->assertJson(['message' => 'Slack이 메시지를 받지 않았어요. webhook URL을 확인해주세요.']);
});

test('the test message needs a saved webhook', function () {
    Notification::fake();

    $this->actingAs(User::factory()->create())->postJson('/api/slack/test')->assertConflict();

    Notification::assertNothingSent();
});

test('the Slack routes need a signed-in user', function () {
    $this->putJson('/api/slack', ['webhook_url' => WEBHOOK])->assertUnauthorized();
    $this->postJson('/api/slack/test')->assertUnauthorized();
});

test('the digest also goes to Slack once a webhook is saved', function () {
    $notification = new WeeklyDigest(now()->subWeek());

    expect($notification->via(User::factory()->create()))->toBe(['mail'])
        ->and($notification->via(slackUser()))->toBe(['mail', 'slack']);
});

test('the Slack digest links this week\'s bookmarks and escapes what users wrote', function () {
    $user = slackUser();
    Bookmark::factory()->for($user)->create([
        'title' => 'Tips <!channel> & tricks', 'url' => 'https://example.com/a?b=1&c=2|x', 'summary' => 'a > b',
        'created_at' => now()->subDay(),
    ]);
    $sent = [];
    fakeSlack($sent);

    $user->notifyNow(new WeeklyDigest(now()->subWeek()), ['slack']);

    $blocks = json_decode((string) $sent[0]['request']->getBody(), true)['blocks'];
    expect($blocks[0])->toMatchArray(['type' => 'header'])
        ->and($blocks[0]['text']['text'])->toBe('이번 주에 저장한 북마크 1개')
        ->and($blocks[1]['text'])->toBe([
            'type' => 'mrkdwn',
            'text' => "*<https://example.com/a?b=1&c=2%7Cx|Tips &lt;!channel&gt; &amp; tricks>*\na &gt; b",
        ])
        ->and($blocks[2]['elements'][0]['url'])->toBe(url('/'));
});

test('the Slack digest shows ten bookmarks and counts the rest', function () {
    $user = slackUser();
    Bookmark::factory()->for($user)->count(12)->create(['created_at' => now()->subDay()]);

    $blocks = (new WeeklyDigest(now()->subWeek()))->toSlack($user)->toArray()['blocks'];

    expect(collect($blocks)->where('type', 'section'))->toHaveCount(10)
        ->and(collect($blocks)->firstWhere('type', 'context')['elements'][0]['text'])
        ->toBe('외 2개는 Markly에서 볼 수 있어요.');
});
