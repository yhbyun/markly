<?php

namespace App\Http\Controllers\Api;

use App\Ai\Agents\BookmarkAssistant;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Models\Conversation;

class AskController extends Controller
{
    /**
     * Answers a question from the signed-in user's own bookmarks. Without a conversation_id
     * the question starts a new conversation; with one it continues that conversation.
     */
    public function store(Request $request): JsonResponse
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

        try {
            $response = (new BookmarkAssistant($user))
                ->continueOrStart($conversationId, as: $user)
                ->prompt($data['question']);
        } catch (AiException|RequestException|ConnectionException $e) {
            report($e);

            return response()->json(['message' => 'AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요'], 502);
        }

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
