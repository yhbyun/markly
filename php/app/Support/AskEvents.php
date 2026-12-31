<?php

namespace App\Support;

use App\Ai\Agents\BookmarkAssistant;
use App\Http\Controllers\Api\AskController;
use App\Models\User;
use Generator;
use Laravel\Ai\Responses\StreamedAgentResponse;
use Laravel\Ai\Streaming\Events\Error;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\ToolCall;
use Throwable;

/**
 * The events of one streamed answer, whatever carries them: server-sent events in the request,
 * or broadcasts from a queued job.
 *
 * "tool" when the assistant starts a search, "delta" for each piece of text, then "done" with the
 * sources and the conversation id, or "error". Text written before a tool call is thrown away,
 * like the page does on a "tool" event, so the answer is what the model wrote after its last search.
 */
class AskEvents
{
    public const FAILED = 'AI가 답하지 못했습니다. 잠시 후 다시 시도해주세요';

    public const EMPTY = 'AI가 답을 마무리하지 못했습니다. 질문을 바꿔 다시 시도해주세요';

    /** @return Generator<int, array{string, array<string, mixed>}> */
    public static function for(User $user, string $question, ?string $conversationId): Generator
    {
        $stream = (new BookmarkAssistant($user))
            ->continueOrStart($conversationId, as: $user)
            ->stream($question)
            ->then(fn (StreamedAgentResponse $done) => AiBudget::record($user, 'ask', $done->usage, $done->meta->model));

        $answer = '';
        try {
            foreach ($stream as $event) {
                if ($event instanceof TextDelta) {
                    $answer .= $event->delta;
                    yield ['delta', ['text' => $event->delta]];
                } elseif ($event instanceof ToolCall) {
                    $answer = '';
                    yield ['tool', ['name' => $event->toolCall->name]];
                } elseif ($event instanceof Error) {
                    throw new \RuntimeException($event->message);
                }
            }
        } catch (Throwable $e) {
            report($e);
            yield ['error', ['message' => self::FAILED]];

            return;
        }

        $answer = trim($answer);
        if ($answer === '') {
            yield ['error', ['message' => self::EMPTY]];

            return;
        }
        yield ['done', [
            'answer' => $answer,
            'sources' => AskController::sources($user, $answer),
            'conversation_id' => $stream->conversationId,
        ]];
    }
}
