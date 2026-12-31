<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** A bookmark is gone. The row no longer exists, so the event carries what listeners need. */
class BookmarkDeleted implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public int $bookmarkId,
        public int $userId,
        public ?string $thumbnailPath,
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

    public function broadcastAs(): string
    {
        return 'BookmarkDeleted';
    }

    /** The owner's other tabs need the id only; the file path stays on the server. */
    public function broadcastWith(): array
    {
        return ['id' => $this->bookmarkId];
    }
}
