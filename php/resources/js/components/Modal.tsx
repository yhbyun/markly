import { useEffect, useId, useRef, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { X } from 'lucide-react';

interface ModalProps {
    open: boolean;
    onClose: () => void;
    title: string;
    children: ReactNode;
    /** Narrower dialog for confirmations. */
    size?: 'sm' | 'md';
    /** While true (e.g. saving), Escape and backdrop clicks do not close the dialog. */
    busy?: boolean;
}

const FOCUSABLE =
    'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/** Where focus goes when the element that opened the dialog no longer exists. */
function fallbackFocusTarget(): HTMLElement | null {
    return document.querySelector<HTMLElement>('#root input[type="search"], #root main [tabindex="-1"]');
}

/** Bottom sheet on mobile, centered dialog on ≥sm screens. */
export function Modal({ open, onClose, title, children, size = 'md', busy = false }: ModalProps) {
    const titleId = useId();
    const panelRef = useRef<HTMLDivElement>(null);
    const onCloseRef = useRef(onClose);
    onCloseRef.current = onClose;
    const busyRef = useRef(busy);
    busyRef.current = busy;
    const requestClose = () => {
        if (!busyRef.current) onCloseRef.current();
    };

    useEffect(() => {
        if (!open) return;
        const previouslyFocused = document.activeElement as HTMLElement | null;
        const prevOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';

        // Hide the app behind the dialog from focus and assistive tech.
        const appRoot = document.getElementById('root');
        const rootWasInert = appRoot?.inert ?? false;
        if (appRoot) appRoot.inert = true;

        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                e.stopPropagation();
                if (!busyRef.current) onCloseRef.current();
                return;
            }
            if (e.key !== 'Tab') return;
            const panel = panelRef.current;
            if (!panel) return;
            const focusables = Array.from(panel.querySelectorAll<HTMLElement>(FOCUSABLE)).filter(
                (el) => !el.closest('[inert]'),
            );
            if (focusables.length === 0) {
                e.preventDefault();
                panel.focus();
                return;
            }
            const first = focusables[0];
            const last = focusables[focusables.length - 1];
            const active = document.activeElement;
            if (e.shiftKey && (active === first || active === panel || !panel.contains(active))) {
                e.preventDefault();
                last.focus();
            } else if (!e.shiftKey && (active === last || !panel.contains(active))) {
                e.preventDefault();
                first.focus();
            }
        };
        document.addEventListener('keydown', onKey);

        const panel = panelRef.current;
        const autofocus = panel?.querySelector<HTMLElement>('[data-autofocus]');
        (autofocus ?? panel)?.focus();

        return () => {
            document.removeEventListener('keydown', onKey);
            document.body.style.overflow = prevOverflow;
            if (appRoot) appRoot.inert = rootWasInert;
            const target =
                previouslyFocused?.isConnected && previouslyFocused !== document.body
                    ? previouslyFocused
                    : fallbackFocusTarget();
            target?.focus?.();
        };
    }, [open]);

    if (!open) return null;

    return createPortal(
        <div className="fixed inset-0 z-50 flex items-end justify-center sm:items-center sm:p-4">
            <div
                className="absolute inset-0 animate-fade-in bg-zinc-950/50 backdrop-blur-[2px]"
                aria-hidden="true"
                onClick={requestClose}
            />
            <div
                ref={panelRef}
                role="dialog"
                aria-modal="true"
                aria-labelledby={titleId}
                tabIndex={-1}
                className={`relative flex max-h-[92dvh] w-full animate-sheet-up flex-col rounded-t-2xl bg-white shadow-2xl outline-none sm:animate-pop-in sm:rounded-2xl dark:bg-zinc-900 dark:ring-1 dark:ring-white/10 ${
                    size === 'sm' ? 'sm:max-w-sm' : 'sm:max-w-lg'
                }`}
            >
                <div
                    className="mx-auto mt-2 h-1.5 w-10 shrink-0 rounded-full bg-zinc-300 sm:hidden dark:bg-zinc-700"
                    aria-hidden="true"
                />
                <div className="flex shrink-0 items-center justify-between px-5 pt-3 pb-2 sm:pt-5">
                    <h2 id={titleId} className="text-lg font-semibold">
                        {title}
                    </h2>
                    <button
                        type="button"
                        onClick={requestClose}
                        disabled={busy}
                        className="-mr-2 disabled:opacity-50 rounded-lg p-2 text-zinc-500 hover:bg-zinc-100 hover:text-zinc-700 dark:hover:bg-zinc-800 dark:hover:text-zinc-200"
                        aria-label="닫기"
                    >
                        <X className="size-5" aria-hidden="true" />
                    </button>
                </div>
                <div className="overflow-y-auto overscroll-contain px-5 pb-[calc(1.25rem+env(safe-area-inset-bottom))] sm:pb-5">
                    {children}
                </div>
            </div>
        </div>,
        document.body,
    );
}
