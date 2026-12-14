import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { CheckCircle2, AlertCircle, Info } from 'lucide-react';

type ToastKind = 'success' | 'error' | 'info';

export interface ToastAction {
    label: string;
    onClick: () => void;
}

interface ToastItem {
    id: number;
    message: string;
    kind: ToastKind;
    action?: ToastAction;
}

interface ToastApi {
    show: (message: string, kind?: ToastKind, action?: ToastAction) => void;
}

const ToastContext = createContext<ToastApi | null>(null);

const ICONS = { success: CheckCircle2, error: AlertCircle, info: Info } as const;
const ICON_COLORS = { success: 'text-emerald-400', error: 'text-rose-400', info: 'text-indigo-300' } as const;

export function ToastProvider({ children }: { children: ReactNode }) {
    const [toasts, setToasts] = useState<ToastItem[]>([]);
    const nextId = useRef(1);
    const timers = useRef(new Set<number>());

    useEffect(() => {
        const pending = timers.current;
        return () => {
            pending.forEach((t) => window.clearTimeout(t));
            pending.clear();
        };
    }, []);

    const dismiss = useCallback((id: number) => setToasts((prev) => prev.filter((t) => t.id !== id)), []);

    const show = useCallback(
        (message: string, kind: ToastKind = 'info', action?: ToastAction) => {
            const id = nextId.current++;
            setToasts((prev) => [...prev.slice(-2), { id, message, kind, action }]);
            const timer = window.setTimeout(
                () => {
                    timers.current.delete(timer);
                    dismiss(id);
                },
                action ? 8000 : 3000,
            );
            timers.current.add(timer);
        },
        [dismiss],
    );

    const value = useMemo(() => ({ show }), [show]);

    return (
        <ToastContext.Provider value={value}>
            {children}
            <div
                role="status"
                aria-live="polite"
                className="pointer-events-none fixed inset-x-0 bottom-0 z-[60] flex flex-col items-center gap-2 px-4 pb-[calc(6rem+env(safe-area-inset-bottom))] sm:pb-8"
            >
                {toasts.map((t) => {
                    const Icon = ICONS[t.kind];
                    return (
                        <div
                            key={t.id}
                            className="pointer-events-auto flex max-w-sm animate-toast-in items-center gap-2 rounded-xl bg-zinc-900/95 px-4 py-3 text-sm text-white shadow-lg ring-1 ring-white/10 backdrop-blur dark:bg-zinc-800/95"
                        >
                            <Icon aria-hidden="true" className={`size-4 shrink-0 ${ICON_COLORS[t.kind]}`} />
                            <span className="min-w-0 wrap-anywhere">{t.message}</span>
                            {t.action && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        dismiss(t.id);
                                        t.action?.onClick();
                                    }}
                                    className="ml-1 shrink-0 rounded-lg bg-white/10 px-2.5 py-1 text-xs font-semibold text-white hover:bg-white/20"
                                >
                                    {t.action.label}
                                </button>
                            )}
                        </div>
                    );
                })}
            </div>
        </ToastContext.Provider>
    );
}

export function useToast(): ToastApi {
    const ctx = useContext(ToastContext);
    if (!ctx) throw new Error('useToast must be used within ToastProvider');
    return ctx;
}
