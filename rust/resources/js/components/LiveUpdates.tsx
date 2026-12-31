import { useEffect, useRef } from 'react';
import { useEcho } from '@laravel/echo-react';

interface Props {
    userId: number;
    /** A bookmark was added or edited in another tab. */
    onSaved: (id: number) => void;
    /** A bookmark was deleted in another tab. */
    onDeleted: (id: number) => void;
}

type Payload = { id: number };

/**
 * Listens on the user's private channel for changes made in their other tabs. The tab that made
 * a change is left out by the server (X-Socket-ID), so it never hears about its own edits.
 */
export function LiveUpdates({ userId, onSaved, onDeleted }: Props) {
    // useEcho keeps the first callbacks it gets; these refs let it call the latest ones.
    const saved = useRef(onSaved);
    const deleted = useRef(onDeleted);
    useEffect(() => {
        saved.current = onSaved;
        deleted.current = onDeleted;
    });

    useEcho<Payload>(`users.${userId}`, 'BookmarkSaved', (e) => saved.current(e.id));
    useEcho<Payload>(`users.${userId}`, 'BookmarkDeleted', (e) => deleted.current(e.id));

    return null;
}
