import { useEffect, useId, useRef, useState } from 'react';
import { LogOut, Mail, MessageSquare, PlugZap } from 'lucide-react';
import { setWeeklyDigest } from '../api';
import type { User } from '../types';
import { safeHttpUrl } from '../lib/url';

interface UserMenuProps {
    user: User;
    onLogout: () => void;
    /** Opens the MCP connection dialog. */
    onOpenMcp: () => void;
    /** Opens the Slack connection dialog. */
    onOpenSlack: () => void;
}

export function UserMenu({ user, onLogout, onOpenMcp, onOpenSlack }: UserMenuProps) {
    const [open, setOpen] = useState(false);
    const [avatarFailed, setAvatarFailed] = useState(false);
    const ref = useRef<HTMLDivElement>(null);
    const buttonRef = useRef<HTMLButtonElement>(null);
    const panelId = useId();
    const avatar = avatarFailed ? null : safeHttpUrl(user.avatarUrl);
    const displayName = user.name?.trim() || user.email.split('@')[0];
    const [digest, setDigest] = useState(user.weeklyDigest);
    const [savingDigest, setSavingDigest] = useState(false);

    const toggleDigest = async () => {
        setSavingDigest(true);
        try {
            setDigest(await setWeeklyDigest(!digest));
        } catch {
            // The switch stays where it was; the server kept the old value.
        } finally {
            setSavingDigest(false);
        }
    };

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
                        role="switch"
                        aria-checked={digest}
                        disabled={savingDigest}
                        onClick={toggleDigest}
                        className="flex w-full items-center gap-2 px-4 py-3 text-left text-sm text-zinc-700 hover:bg-zinc-50 disabled:opacity-60 dark:text-zinc-300 dark:hover:bg-zinc-800"
                    >
                        <Mail className="size-4" aria-hidden="true" />
                        <span className="flex-1">주간 메일</span>
                        <span
                            aria-hidden="true"
                            className={`relative h-5 w-9 rounded-full transition ${digest ? 'bg-indigo-600' : 'bg-zinc-300 dark:bg-zinc-700'}`}
                        >
                            <span
                                className={`absolute top-0.5 size-4 rounded-full bg-white shadow transition-all ${digest ? 'left-[18px]' : 'left-0.5'}`}
                            />
                        </span>
                    </button>
                    <button
                        type="button"
                        onClick={() => {
                            setOpen(false);
                            onOpenSlack();
                        }}
                        className="flex w-full items-center gap-2 px-4 py-3 text-left text-sm text-zinc-700 hover:bg-zinc-50 dark:text-zinc-300 dark:hover:bg-zinc-800"
                    >
                        <MessageSquare className="size-4" aria-hidden="true" />
                        Slack 연결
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
