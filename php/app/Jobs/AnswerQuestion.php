<?php

namespace App\Jobs;

use App\Models\User;
use App\Support\AskEvents;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Broadcast;
use Throwable;

/**
 * Writes an answer in a worker and sends it to the asker's channel piece by piece, as the
 * request-held stream does with server-sent events. Every tab of the user gets the events;
 * the one that asked picks its own by the ask id it chose.
 */
class AnswerQuestion implements ShouldQueue
{
    use Queueable;

    /** A second try would bill the model again and repeat text the page already showed. */
    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(
        public int $userId,
        public string $question,
        public ?string $conversationId,
        public string $askId,
    ) {
        $this->onQueue('asks');
    }

    public function handle(): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        foreach (AskEvents::for($user, $this->question, $this->conversationId) as [$type, $data]) {
            if ($type === 'done') {
                // Reverb refuses a publish over 10 KB, and a long Korean answer, escaped to JSON,
                // can pass that. The page already has the text from the deltas.
                unset($data['answer']);
            }
            $this->send($type, $data);
        }
    }

    public function failed(?Throwable $e): void
    {
        $this->send('error', ['message' => AskEvents::FAILED]);
    }

    /**
     * Sent at once, not queued: each piece would otherwise wait for a worker, and the pieces
     * could arrive out of order. A piece that can't be sent is lost; the answer goes on.
     */
    private function send(string $type, array $data): void
    {
        try {
            Broadcast::on(new PrivateChannel("users.{$this->userId}"))
                ->as('AskUpdate')
                ->with(['ask_id' => $this->askId, 'type' => $type, ...$data])
                ->sendNow();
        } catch (BroadcastException $e) {
            report($e);
        }
    }
}
