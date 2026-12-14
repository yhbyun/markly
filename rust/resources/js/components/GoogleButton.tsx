import { usePage } from '@inertiajs/react';
import type { SharedProps } from '../types';

interface GoogleButtonProps {
    label: string;
}

/**
 * Starts the server-side Google OAuth redirect. A plain link, not an Inertia visit: the browser
 * leaves the app for Google and comes back to /auth/google/callback. Hidden when the server has no
 * Google credentials.
 */
export function GoogleButton({ label }: GoogleButtonProps) {
    if (!usePage<SharedProps>().props.googleLogin) return null;

    return (
        <div>
            <div className="my-5 flex items-center gap-3 text-xs text-zinc-400">
                <span className="h-px flex-1 bg-zinc-200 dark:bg-zinc-800" />
                또는
                <span className="h-px flex-1 bg-zinc-200 dark:bg-zinc-800" />
            </div>
            <a
                href="/auth/google/redirect"
                className="inline-flex w-full items-center justify-center gap-2.5 rounded-full border border-zinc-300 bg-white px-4 py-2.5 text-sm font-medium text-zinc-800 hover:bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900 dark:text-zinc-100 dark:hover:bg-zinc-800"
            >
                <svg viewBox="0 0 48 48" className="size-4" aria-hidden="true">
                    <path fill="#FFC107" d="M43.6 20.5H42V20H24v8h11.3C33.7 32.7 29.2 36 24 36c-6.6 0-12-5.4-12-12s5.4-12 12-12c3.1 0 5.8 1.2 7.9 3.1l5.7-5.7C34 6.1 29.3 4 24 4 12.9 4 4 12.9 4 24s8.9 20 20 20 20-8.9 20-20c0-1.3-.1-2.4-.4-3.5z" />
                    <path fill="#FF3D00" d="M6.3 14.7l6.6 4.8C14.7 15.1 19 12 24 12c3.1 0 5.8 1.2 7.9 3.1l5.7-5.7C34 6.1 29.3 4 24 4 16.3 4 9.7 8.3 6.3 14.7z" />
                    <path fill="#4CAF50" d="M24 44c5.2 0 9.9-2 13.4-5.2l-6.2-5.2C29.2 35.1 26.7 36 24 36c-5.2 0-9.6-3.3-11.3-7.9l-6.5 5C9.5 39.6 16.2 44 24 44z" />
                    <path fill="#1976D2" d="M43.6 20.5H42V20H24v8h11.3c-.8 2.2-2.2 4.2-4.1 5.6l6.2 5.2C37 39.2 44 34 44 24c0-1.3-.1-2.4-.4-3.5z" />
                </svg>
                {label}
            </a>
        </div>
    );
}
