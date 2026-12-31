<?php

namespace App\Http\Controllers\Api;

use App\Ai\Agents\BookmarkAssistant;
use App\Http\Controllers\Controller;
use App\Jobs\AnswerQuestion;
use App\Models\User;
use App\Support\AiBudget;
use App\Support\AskEvents;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\StreamedEvent;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Models\Conversation;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AskController extends Controller
{
    /**
     * Answers a question from the signed-in user's own bookmarks. Without a conversation_id
     * the question starts a new conversation; with one it continues that conversation.
     * A request that accepts text/event-stream gets the answer as it is written.
     */
    public function store(Request $request): JsonResponse|StreamedResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:500'],
            'conversation_id' => ['nullable', 'string', 'uuid'],
        ]);
        $user = $request->user();
        $conversationId = $data['conversation_id'] ?? null;

        if ($refused = $this->refuse($user, $conversationId)) {
            return $refused;
        }

        if (str_contains((string) $request->header('Accept'), 'text/event-stream')) {
            return $this->stream($user, $data['question'], $conversationId);
        }

        try {
            $response = (new BookmarkAssistant($user))
                ->continueOrStart($conversationId, as: $user)
                ->prompt($data['question']);
        } catch (AiException|RequestException|ConnectionException $e) {
            report($e);

            return response()->json(['message' => AskEvents::FAILED], 502);
        }
        // Usage covers every step of the run: each tool round trip sends the whole history again.
        AiBudget::record($user, 'ask', $response->usage, $response->meta->model);

        $answer = trim($response->text);
        if ($answer === '') {
            // The model can end on a tool call or an empty turn; there is nothing to show.
            return response()->json(['message' => AskEvents::EMPTY], 502);
        }

        return response()->json([
            'answer' => $answer,
            'sources' => self::sources($user, $answer),
            'conversation_id' => $response->conversationId,
        ]);
    }

    /**
     * Server-sent events, written while the request is held open. See AskEvents.
     */
    private function stream(User $user, string $question, ?string $conversationId): StreamedResponse
    {
        return response()->eventStream(function () use ($user, $question, $conversationId) {
            foreach (AskEvents::for($user, $question, $conversationId) as [$type, $data]) {
                yield self::event($type, $data);
            }
        }, endStreamWith: null);
    }

    /**
     * The same answer written by a queue worker and broadcast on the user's channel. The page
     * picks a random ask id and listens for it before asking; this request only checks and queues.
     */
    public function queue(Request $request): JsonResponse
    {
        $data = $request->validate([
            'question' => ['required', 'string', 'max:500'],
            'conversation_id' => ['nullable', 'string', 'uuid'],
            'ask_id' => ['required', 'string', 'uuid'],
        ]);
        $user = $request->user();
        if ($refused = $this->refuse($user, $data['conversation_id'] ?? null)) {
            return $refused;
        }

        AnswerQuestion::dispatch($user->id, $data['question'], $data['conversation_id'] ?? null, $data['ask_id']);

        return response()->json(['ask_id' => $data['ask_id']], 202);
    }

    /** A conversation that isn't the user's, or a used-up budget. */
    private function refuse(User $user, ?string $conversationId): ?JsonResponse
    {
        // continue() loads whatever conversation it is given, so the owner is checked here.
        if ($conversationId !== null
            && ! Conversation::whereKey($conversationId)->whereMorphedTo('participant', $user)->exists()) {
            return response()->json(['message' => '대화를 찾을 수 없습니다. 새 대화로 다시 물어봐주세요'], 404);
        }

        if (AiBudget::exceeded($user)) {
            return response()->json(['message' => AiBudget::MESSAGE], 429);
        }

        return null;
    }

    private static function event(string $name, array $data): StreamedEvent
    {
        return new StreamedEvent($name, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The bookmarks the answer cites as [#id], in the order it cites them. Ids are looked up
     * among the user's own bookmarks again, so an id the model made up turns into nothing.
     *
     * @return list<array{id: int, title: string, url: string}>
     */
    public static function sources(User $user, string $answer): array
    {
        preg_match_all('/\[#(\d+)\]/', $answer, $matches);
        $ids = array_values(array_unique(array_map('intval', $matches[1])));
        if ($ids === []) {
            return [];
        }

        $found = $user->bookmarks()->whereIn('id', $ids)->get(['id', 'title', 'url'])->keyBy('id');

        return collect($ids)
            ->filter(fn (int $id) => $found->has($id))
            ->map(fn (int $id) => ['id' => $id, 'title' => $found[$id]->title, 'url' => $found[$id]->url])
            ->values()
            ->all();
    }
}
