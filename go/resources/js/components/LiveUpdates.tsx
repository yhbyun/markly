import { useEffect, useRef } from 'react';
import { useConnectionStatus, useEcho } from '@laravel/echo-react';

interface Props {
    userId: number;
    /** A bookmark was added or edited in another tab. */
    onSaved: (id: number) => void;
    /** A bookmark was deleted in another tab. */
    onDeleted: (id: number) => void;
    /** A queue worker finished a bookmark's screenshot or AI analysis. */
    onProcessed: (id: number) => void;
    /** The connection came back after a drop: events sent meanwhile were lost. */
    onReconnected: () => void;
}

type Payload = { id: number };

/**
 * Listens on the user's private channel. Saved and Deleted come from the user's other tabs; the
 * tab that made a change is left out by the server (X-Socket-ID), so it never hears about its own
 * edits. Processed comes from the queue workers and reaches every tab.
 */
export function LiveUpdates({ userId, onSaved, onDeleted, onProcessed, onReconnected }: Props) {
    // useEcho keeps the first callbacks it gets; these refs let it call the latest ones.
    const handlers = useRef({ onSaved, onDeleted, onProcessed, onReconnected });
    useEffect(() => {
        handlers.current = { onSaved, onDeleted, onProcessed, onReconnected };
    });

    useEcho<Payload>(`users.${userId}`, 'BookmarkSaved', (e) => handlers.current.onSaved(e.id));
    useEcho<Payload>(`users.${userId}`, 'BookmarkDeleted', (e) => handlers.current.onDeleted(e.id));
    useEcho<Payload>(`users.${userId}`, 'BookmarkProcessed', (e) => handlers.current.onProcessed(e.id));

    // Pusher reconnects on its own and Echo joins the channel again, but nothing replays what was
    // broadcast while the socket was down.
    const status = useConnectionStatus();
    const wasConnected = useRef(false);
    const dropped = useRef(false);
    useEffect(() => {
        if (status === 'connected') {
            if (wasConnected.current && dropped.current) handlers.current.onReconnected();
            wasConnected.current = true;
            dropped.current = false;
        } else if (wasConnected.current) {
            dropped.current = true;
        }
    }, [status]);

    return null;
}
