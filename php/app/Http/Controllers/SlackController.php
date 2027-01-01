<?php

namespace App\Http\Controllers;

use App\Notifications\SlackConnected;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/** The Slack dialog: paste an incoming webhook, send a test message, or disconnect. */
class SlackController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        // Only Slack's own host: the server posts to this URL, so any other host would let a user
        // point Markly at an address inside the network.
        $prefix = config('services.slack.webhook_prefix');
        $validated = $request->validate([
            'webhook_url' => ['required', 'string', 'max:255', 'url', 'starts_with:'.$prefix],
        ], [
            'webhook_url.starts_with' => "{$prefix} 로 시작하는 Slack webhook URL을 넣어주세요.",
        ]);
        $request->user()->forceFill(['slack_webhook_url' => $validated['webhook_url']])->save();

        return response()->json(['slackConnected' => true]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $request->user()->forceFill(['slack_webhook_url' => null])->save();

        return response()->json(['slackConnected' => false]);
    }

    /** Sends now, not on the queue, so the dialog can say whether Slack took the message. */
    public function test(Request $request): Response|JsonResponse
    {
        $user = $request->user();
        if (! $user->slack_webhook_url) {
            return response()->json(['message' => '먼저 Slack webhook URL을 저장해주세요.'], 409);
        }

        try {
            $user->notifyNow(new SlackConnected);
        } catch (GuzzleException $e) {
            Log::warning('Slack test message failed', ['user' => $user->id, 'error' => $e->getMessage()]);

            // 422, not 502: the URL the user saved is what's wrong, and the dialog shows 4xx messages.
            return response()->json(['message' => 'Slack이 메시지를 받지 않았어요. webhook URL을 확인해주세요.'], 422);
        }

        return response()->noContent();
    }
}
