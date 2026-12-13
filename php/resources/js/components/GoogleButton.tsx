import { usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import type { SharedProps } from '../types';

interface GoogleCredentialResponse {
    credential: string;
}

interface GoogleAccountsId {
    initialize: (config: { client_id: string; callback: (res: GoogleCredentialResponse) => void }) => void;
    renderButton: (
        parent: HTMLElement,
        options: {
            type?: 'standard' | 'icon';
            theme?: 'outline' | 'filled_blue' | 'filled_black';
            size?: 'large' | 'medium' | 'small';
            text?: 'signin_with' | 'signup_with' | 'continue_with' | 'signin';
            shape?: 'rectangular' | 'pill' | 'circle' | 'square';
            width?: number;
            locale?: string;
        },
    ) => void;
}

declare global {
    interface Window {
        google?: { accounts: { id: GoogleAccountsId } };
    }
}

const GSI_SRC = 'https://accounts.google.com/gsi/client';
let scriptPromise: Promise<void> | null = null;

function loadGsiScript(): Promise<void> {
    if (window.google?.accounts?.id) return Promise.resolve();
    if (!scriptPromise) {
        scriptPromise = new Promise<void>((resolve, reject) => {
            const script = document.createElement('script');
            script.src = GSI_SRC;
            script.async = true;
            script.defer = true;
            script.onload = () => resolve();
            script.onerror = () => {
                scriptPromise = null;
                reject(new Error('Google 스크립트를 불러오지 못했어요.'));
            };
            document.head.appendChild(script);
        });
    }
    return scriptPromise;
}

interface GoogleButtonProps {
    text: 'signin_with' | 'signup_with';
    onCredential: (credential: string) => void;
}

/** Renders the Google Identity Services button only when the server exposes a client id. */
export function GoogleButton({ text, onCredential }: GoogleButtonProps) {
    const containerRef = useRef<HTMLDivElement>(null);
    const clientId = usePage<SharedProps>().props.googleClientId;
    const callbackRef = useRef(onCredential);
    callbackRef.current = onCredential;

    useEffect(() => {
        if (!clientId) return;
        let cancelled = false;
        loadGsiScript()
            .then(() => {
                const el = containerRef.current;
                const gsi = window.google?.accounts.id;
                if (cancelled || !el || !gsi) return;
                gsi.initialize({ client_id: clientId, callback: (res) => callbackRef.current(res.credential) });
                el.innerHTML = '';
                gsi.renderButton(el, {
                    type: 'standard',
                    theme: 'outline',
                    size: 'large',
                    text,
                    shape: 'pill',
                    width: Math.min(el.offsetWidth || 320, 400),
                    locale: 'ko',
                });
            })
            .catch(() => {
                // Script blocked (e.g. ad blocker): email login remains available.
            });
        return () => {
            cancelled = true;
        };
    }, [clientId, text]);

    if (!clientId) return null;

    return (
        <div>
            <div className="my-5 flex items-center gap-3 text-xs text-zinc-400">
                <span className="h-px flex-1 bg-zinc-200 dark:bg-zinc-800" />
                또는
                <span className="h-px flex-1 bg-zinc-200 dark:bg-zinc-800" />
            </div>
            <div ref={containerRef} className="flex min-h-11 justify-center" />
        </div>
    );
}
