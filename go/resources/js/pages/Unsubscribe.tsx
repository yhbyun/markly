import { useState } from 'react';
import { Logo } from '../components/Logo';
import { request } from '../api';

interface Props {
    email: string;
    unsubscribed: boolean;
}

/** The page behind the unsubscribe link in the digest mail. It works signed out. */
export default function Unsubscribe({ email, unsubscribed }: Props) {
    const [done, setDone] = useState(unsubscribed);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);

    const confirm = async () => {
        setBusy(true);
        setFailed(false);
        try {
            // The same signed URL, so the signature in the query string comes along.
            await request('POST', window.location.pathname + window.location.search);
            setDone(true);
        } catch {
            setFailed(true);
        } finally {
            setBusy(false);
        }
    };

    return (
        <main className="flex min-h-dvh flex-col items-center justify-center px-6 text-center">
            <Logo />
            <div className="mt-10 w-full max-w-sm rounded-2xl bg-white p-8 shadow-sm ring-1 ring-zinc-200 dark:bg-zinc-900 dark:ring-zinc-800">
                {done ? (
                    <>
                        <h1 className="text-lg font-bold">주간 메일을 껐어요</h1>
                        <p className="mt-2 text-sm text-zinc-500">
                            {email}로 더 이상 보내지 않아요. 로그인한 뒤 사용자 메뉴에서 다시 켤 수 있어요.
                        </p>
                    </>
                ) : (
                    <>
                        <h1 className="text-lg font-bold">주간 메일을 끌까요?</h1>
                        <p className="mt-2 text-sm text-zinc-500">{email}로 월요일마다 가는 북마크 요약 메일이에요.</p>
                        <button
                            type="button"
                            onClick={confirm}
                            disabled={busy}
                            className="mt-6 w-full rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-60"
                        >
                            수신 거부
                        </button>
                        {failed && <p className="mt-3 text-sm text-red-600">처리하지 못했어요. 잠시 후 다시 시도해 주세요.</p>}
                    </>
                )}
            </div>
        </main>
    );
}
