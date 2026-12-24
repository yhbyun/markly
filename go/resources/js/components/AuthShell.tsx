import type { ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { Logo } from './Logo';

export const authInputCls =
    'w-full rounded-xl border border-zinc-200 bg-white px-3.5 py-2.5 text-sm outline-none transition placeholder:text-zinc-400 focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 dark:border-zinc-700 dark:bg-zinc-950';

export function AuthShell({ title, subtitle, children }: { title: string; subtitle: string; children: ReactNode }) {
    return (
        <main className="flex min-h-dvh flex-col items-center justify-center bg-linear-to-b from-indigo-50/60 to-zinc-50 px-4 pt-[env(safe-area-inset-top)] pb-[calc(2rem+env(safe-area-inset-bottom))] dark:from-indigo-950/20 dark:to-zinc-950">
            <Link href="/" className="mb-8" aria-label="Markly 홈">
                <Logo />
            </Link>
            <div className="w-full max-w-sm rounded-2xl bg-white p-6 shadow-sm ring-1 ring-zinc-200/80 sm:p-8 dark:bg-zinc-900 dark:ring-zinc-800">
                <h1 className="text-xl font-bold">{title}</h1>
                <p className="mt-1 text-sm text-zinc-500">{subtitle}</p>
                <div className="mt-6">{children}</div>
            </div>
        </main>
    );
}
