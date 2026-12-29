import { MessageCircleQuestion, Send } from 'lucide-react';
import { type FormEvent, Fragment, useState } from 'react';
import { type AskAnswer, ApiError, api, statusMessage } from '../api';
import { Spinner } from './Spinner';

/** "내 북마크에 물어보기": one question, one answer with the cited bookmarks linked. */
export function AskPanel() {
    const [question, setQuestion] = useState('');
    const [asking, setAsking] = useState(false);
    const [result, setResult] = useState<AskAnswer | null>(null);
    const [error, setError] = useState<string | null>(null);

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        const q = question.trim();
        if (!q || asking) return;
        setAsking(true);
        setError(null);
        try {
            setResult(await api.ask(q));
        } catch (err) {
            setResult(null);
            setError(err instanceof ApiError ? err.message : statusMessage(0));
        } finally {
            setAsking(false);
        }
    };

    return (
        <section className="mt-4 rounded-2xl border border-zinc-200 bg-white p-3 shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
            <form onSubmit={submit} className="flex items-center gap-2">
                <MessageCircleQuestion className="ml-1 size-5 shrink-0 text-indigo-500" aria-hidden="true" />
                <input
                    type="text"
                    value={question}
                    onChange={(e) => setQuestion(e.target.value)}
                    maxLength={500}
                    placeholder="내 북마크에 물어보기 (예: 큐 재시도 설정을 다룬 글이 있었나?)"
                    aria-label="내 북마크에 질문"
                    className="min-w-0 flex-1 bg-transparent py-1.5 text-sm outline-none placeholder:text-zinc-400"
                />
                <button
                    type="submit"
                    disabled={asking || !question.trim()}
                    className="inline-flex items-center gap-1.5 rounded-xl bg-indigo-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                >
                    {asking ? <Spinner className="size-4" /> : <Send className="size-4" aria-hidden="true" />}
                    묻기
                </button>
            </form>

            {asking && <p className="mt-3 px-1 text-sm text-zinc-500">AI가 북마크를 찾아보는 중이에요</p>}
            {error && !asking && (
                <p role="alert" className="mt-3 px-1 text-sm text-red-600 dark:text-red-400">
                    {error}
                </p>
            )}
            {result && !asking && <Answer result={result} />}
        </section>
    );
}

function Answer({ result }: { result: AskAnswer }) {
    const byId = new Map(result.sources.map((s) => [s.id, s]));
    // "[#12]" becomes a small link to that bookmark when it is one of the sources.
    const parts = result.answer.split(/(\[#\d+\])/);

    return (
        <div className="mt-3 border-t border-zinc-100 px-1 pt-3 dark:border-zinc-800">
            <p className="text-sm leading-6 whitespace-pre-line text-zinc-700 dark:text-zinc-200">
                {parts.map((part, i) => {
                    const id = /^\[#(\d+)\]$/.exec(part)?.[1];
                    const source = id ? byId.get(Number(id)) : undefined;
                    if (!source) return <Fragment key={i}>{part}</Fragment>;
                    return (
                        <a
                            key={i}
                            href={source.url}
                            target="_blank"
                            rel="noopener noreferrer"
                            title={source.title}
                            className="mx-0.5 rounded bg-indigo-50 px-1 text-xs font-medium text-indigo-700 hover:underline dark:bg-indigo-500/10 dark:text-indigo-300"
                        >
                            {result.sources.indexOf(source) + 1}
                        </a>
                    );
                })}
            </p>
            {result.sources.length > 0 && (
                <ol className="mt-3 space-y-1 text-sm">
                    {result.sources.map((s, i) => (
                        <li key={s.id} className="flex gap-2">
                            <span className="text-xs leading-5 text-indigo-600 dark:text-indigo-300">{i + 1}</span>
                            <a
                                href={s.url}
                                target="_blank"
                                rel="noopener noreferrer"
                                className="truncate text-zinc-600 hover:underline dark:text-zinc-300"
                            >
                                {s.title}
                            </a>
                        </li>
                    ))}
                </ol>
            )}
        </div>
    );
}
