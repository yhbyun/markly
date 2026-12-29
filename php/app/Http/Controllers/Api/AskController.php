<?php

namespace App\Http\Controllers\Api;

use App\Ai\Agents\BookmarkAssistant;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AiBudget;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\StreamedEvent;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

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

        // continue() loads whatever conversation it is given, so the owner is checked here.
        if ($conversationId !== null
            && ! Conversation::whereKey($conversationId)->whereMorphedTo('participant', $user)->exists()) {
            return response()->json(['message' => '대화를 찾을 수 없습니다. 새 대화로 다시 물어봐주세요'], 404);
        }

        if (AiBudget::exceeded($user)) {
            return response()->json(['message' => AiBudget::MESSAGE], 429);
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

            return response()->json(['message' => 'AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요'], 502);
        }
        // Usage covers every step of the run: each tool round trip sends the whole history again.
        AiBudget::record($user, 'ask', $response->usage, $response->meta->model);

        $answer = trim($response->text);
        if ($answer === '') {
            // The model can end on a tool call or an empty turn; there is nothing to show.
            return response()->json(['message' => 'AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요'], 502);
        }

        return response()->json([
            'answer' => $answer,
            'sources' => self::sources($user, $answer),
            'conversation_id' => $response->conversationId,
        ]);
    }

    /**
     * Server-sent events: "tool" when the assistant starts a search, "delta" for each piece of
     * text, then "done" with the whole answer, its sources and the conversation id, or "error".
     * Text written before a tool call is thrown away, like the page does on a "tool" event, so
     * the answer is what the model wrote after its last search.
     */
    private function stream(User $user, string $question, ?string $conversationId): StreamedResponse
    {
        $stream = (new BookmarkAssistant($user))
            ->continueOrStart($conversationId, as: $user)
            ->stream($question)
            ->then(fn (StreamedAgentResponse $done) => AiBudget::record($user, 'ask', $done->usage, $done->meta->model));

        return response()->eventStream(function () use ($stream, $user) {
            $answer = '';
            try {
                foreach ($stream as $event) {
                    if ($event instanceof TextDelta) {
                        $answer .= $event->delta;
                        yield self::event('delta', ['text' => $event->delta]);
                    } elseif ($event instanceof ToolCall) {
                        $answer = '';
                        yield self::event('tool', ['name' => $event->toolCall->name]);
                    } elseif ($event instanceof Error) {
                        throw new \RuntimeException($event->message);
                    }
                }
            } catch (Throwable $e) {
                report($e);
                yield self::event('error', ['message' => 'AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요']);

                return;
            }

            $answer = trim($answer);
            if ($answer === '') {
                yield self::event('error', ['message' => 'AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요']);

                return;
            }
            yield self::event('done', [
                'answer' => $answer,
                'sources' => self::sources($user, $answer),
                'conversation_id' => $stream->conversationId,
            ]);
        }, endStreamWith: null);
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
