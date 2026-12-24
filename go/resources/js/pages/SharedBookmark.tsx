import { Head, Link } from '@inertiajs/react';
import { ExternalLink } from 'lucide-react';
import type { PublicBookmark } from '../api';
import { BookmarkCard } from '../components/BookmarkCard';
import { Logo } from '../components/Logo';
import { safeHttpUrl } from '../lib/url';

interface Props {
    bookmark: PublicBookmark;
    owner: { name: string | null };
}

export function SharedShell({ children }: { children: React.ReactNode }) {
    return (
        <main className="flex min-h-dvh flex-col items-center px-4 pt-[calc(2.5rem+env(safe-area-inset-top))] pb-[calc(2.5rem+env(safe-area-inset-bottom))]">
            <Link href="/" aria-label="Markly 홈">
                <Logo />
            </Link>
            <div className="mt-10 w-full max-w-md">
                {children}
                <p className="mt-8 text-center text-sm text-zinc-500">
                    나만의 북마크를 정리하고 싶다면{' '}
                    <Link href="/signup" className="font-semibold text-indigo-600 hover:underline dark:text-indigo-400">
                        Markly 시작하기
                    </Link>
                </p>
            </div>
        </main>
    );
}

export default function SharedBookmark({ bookmark, owner }: Props) {
    const href = safeHttpUrl(bookmark.url);

    return (
        <SharedShell>
            <Head title={bookmark.title ?? 'Markly'} />
            <p className="mb-4 text-center text-sm text-zinc-500">
                <span className="font-semibold text-zinc-700 dark:text-zinc-300">
                    {owner.name?.trim() || 'Markly 사용자'}
                </span>
                님이 공유한 북마크
            </p>
            <BookmarkCard bookmark={bookmark} />
            {href && (
                <a
                    href={href}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="mt-4 flex w-full items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 py-3 text-sm font-semibold text-white hover:bg-indigo-700"
                >
                    페이지 열기
                    <ExternalLink className="size-4" aria-hidden="true" />
                </a>
            )}
        </SharedShell>
    );
}
