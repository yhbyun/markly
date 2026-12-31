import { useEffect, useId, useRef, useState } from 'react';
import { LogOut, PlugZap } from 'lucide-react';
import type { User } from '../types';
import { safeHttpUrl } from '../lib/url';

interface UserMenuProps {
    user: User;
    onLogout: () => void;
    /** Opens the MCP connection dialog. */
    onOpenMcp: () => void;
}

export function UserMenu({ user, onLogout, onOpenMcp }: UserMenuProps) {
    const [open, setOpen] = useState(false);
    const [avatarFailed, setAvatarFailed] = useState(false);
    const ref = useRef<HTMLDivElement>(null);
    const buttonRef = useRef<HTMLButtonElement>(null);
    const panelId = useId();
    const avatar = avatarFailed ? null : safeHttpUrl(user.avatarUrl);
    const displayName = user.name?.trim() || user.email.split('@')[0];

    useEffect(() => {
        if (!open) return;
        const onDown = (e: PointerEvent) => {
            if (!ref.current?.contains(e.target as Node)) setOpen(false);
        };
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') {
                setOpen(false);
                buttonRef.current?.focus();
            }
        };
        document.addEventListener('pointerdown', onDown);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('pointerdown', onDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    return (
        <div className="relative" ref={ref}>
            <button
                ref={buttonRef}
                type="button"
                onClick={() => setOpen((o) => !o)}
                aria-expanded={open}
                aria-controls={open ? panelId : undefined}
                aria-label="사용자 메뉴"
                className="flex size-9 items-center justify-center overflow-hidden rounded-full bg-indigo-100 text-sm font-semibold text-indigo-700 ring-2 ring-white transition hover:ring-indigo-200 dark:bg-indigo-500/20 dark:text-indigo-300 dark:ring-zinc-900"
            >
                {avatar ? (
                    <img
                        src={avatar}
                        alt=""
                        referrerPolicy="no-referrer"
                        onError={() => setAvatarFailed(true)}
                        className="size-full object-cover"
                    />
                ) : (
                    displayName.charAt(0).toUpperCase()
                )}
            </button>
            {open && (
                <div
                    id={panelId}
                    className="absolute right-0 z-40 mt-2 w-60 animate-pop-in overflow-hidden rounded-xl bg-white shadow-lg ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800"
                >
                    <div className="border-b border-zinc-100 px-4 py-3 dark:border-zinc-800">
                        <p className="truncate text-sm font-semibold">{displayName}</p>
                        <p className="truncate text-xs text-zinc-500">{user.email}</p>
                    </div>
                    <button
                        type="button"
                        onClick={() => {
                            setOpen(false);
                            onOpenMcp();
                        }}
                        className="flex w-full items-center gap-2 px-4 py-3 text-left text-sm text-zinc-700 hover:bg-zinc-50 dark:text-zinc-300 dark:hover:bg-zinc-800"
                    >
                        <PlugZap className="size-4" aria-hidden="true" />
                        MCP 연결
                    </button>
                    <button
                        type="button"
                        onClick={() => {
                            setOpen(false);
                            onLogout();
                        }}
                        className="flex w-full items-center gap-2 px-4 py-3 text-left text-sm text-zinc-700 hover:bg-zinc-50 dark:text-zinc-300 dark:hover:bg-zinc-800"
                    >
                        <LogOut className="size-4" aria-hidden="true" />
                        로그아웃
                    </button>
                </div>
            )}
        </div>
    );
}
