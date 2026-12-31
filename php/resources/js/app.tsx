import '../css/app.css';
import { createInertiaApp, router } from '@inertiajs/react';
import { configureEcho } from '@laravel/echo-react';

// The Reverb server's address comes from the VITE_REVERB_* variables. Events arrive under their
// plain names (BookmarkSaved), the same from the PHP, Rust and Go servers.
configureEcho({
    broadcaster: 'reverb',
    namespace: false,
});

void createInertiaApp({
    serverHead: true,
    progress: {
        color: '#4f46e5',
    },
});

if (import.meta.env.DEV && typeof document !== 'undefined') {
    document.addEventListener('laravel:restarted', (event) => {
        event.preventDefault();
        router.reload();
    });
}
