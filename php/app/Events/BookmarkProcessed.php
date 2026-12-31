<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A queue worker finished a bookmark's screenshot or AI analysis, or gave up on it.
 * Every open tab of the owner hears about it, including the one that saved the bookmark,
 * and fetches the bookmark again.
 *
 * Queued like the other broadcasts, not sent from inside the job: if Reverb is down, only the
 * broadcast job fails, and the screenshot or summary the job just stored stays.
 */
class BookmarkProcessed implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public int $bookmarkId,
        public int $userId,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("users.{$this->userId}");
    }

    /** Its own queue, which the worker empties first; see BookmarkSaved. */
    public function broadcastQueue(): string
    {
        return 'broadcasts';
    }

    /** The class name without its namespace, as the Rust and Go apps send it. */
    public function broadcastAs(): string
    {
        return 'BookmarkProcessed';
    }

    /** @return array{id: int} */
    public function broadcastWith(): array
    {
        return ['id' => $this->bookmarkId];
    }
}
