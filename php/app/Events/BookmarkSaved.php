<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A bookmark was added or edited. The owner's other tabs hear about it and fetch the bookmark,
 * so the payload is only its id.
 */
class BookmarkSaved implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public int $bookmarkId,
        public int $userId,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel("users.{$this->userId}");
    }

    /**
     * Its own queue, which the worker empties first: on the default queue the broadcast would
     * wait behind the screenshot and analysis jobs that the same save queued.
     */
    public function broadcastQueue(): string
    {
        return 'broadcasts';
    }

    /** The class name without its namespace, as the Rust and Go apps send it. */
    public function broadcastAs(): string
    {
        return 'BookmarkSaved';
    }

    /** @return array{id: int} */
    public function broadcastWith(): array
    {
        return ['id' => $this->bookmarkId];
    }
}
