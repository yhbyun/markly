import { Link } from '@inertiajs/react';
import { Logo } from '../components/Logo';
import { SharedShell } from './SharedBookmark';

interface Props {
    error: { status: number; message: string };
}

export default function Error({ error }: Props) {
    if (error.status === 404 && typeof window !== 'undefined' && window.location.pathname.startsWith('/s/')) {
        return (
            <SharedShell>
                <div className="rounded-2xl bg-white p-8 text-center shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800">
                    <h1 className="text-lg font-bold">공유된 북마크를 찾을 수 없어요</h1>
                    <p className="mt-2 text-sm text-zinc-500">이 링크는 더 이상 공유되지 않거나 존재하지 않아요.</p>
                </div>
            </SharedShell>
        );
    }

    const notFound = error.status === 404;
    return (
        <main className="flex min-h-dvh flex-col items-center justify-center px-6 text-center">
            <Logo />
            <p className="mt-10 text-6xl font-extrabold text-indigo-600 dark:text-indigo-400">{error.status}</p>
            <h1 className="mt-3 text-xl font-bold">{notFound ? '페이지를 찾을 수 없어요' : '문제가 발생했어요'}</h1>
            <p className="mt-2 text-sm text-zinc-500">{notFound ? '주소가 올바른지 확인해 주세요.' : error.message}</p>
            <Link
                href="/"
                className="mt-8 rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700"
            >
                홈으로 가기
            </Link>
        </main>
    );
}
