import { MessageCircleQuestion, RotateCcw, Send } from 'lucide-react';
import { type FormEvent, Fragment, useCallback, useEffect, useState } from 'react';
import { type AiUsage, type AskAnswer, ApiError, api, askQueued, statusMessage } from '../api';
import { Spinner } from './Spinner';

interface Turn {
    question: string;
    result: AskAnswer;
}

/** The turn being answered: the text so far, and whether the AI is searching right now. */
interface Live {
    question: string;
    text: string;
    searching: boolean;
}

/**
 * "내 북마크에 물어보기": a short conversation. Each answer comes back with a conversation id,
 * and the next question sends it, so the server can show the model the earlier turns. The
 * answer is written by a queue worker and streams in over the websocket as it is written; once
 * it is done, the cited bookmarks become links.
 */
export function AskPanel({ userId }: { userId: number }) {
    const [question, setQuestion] = useState('');
    const [asking, setAsking] = useState(false);
    const [live, setLive] = useState<Live | null>(null);
    const [turns, setTurns] = useState<Turn[]>([]);
    const [conversationId, setConversationId] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [usage, setUsage] = useState<AiUsage | null>(null);

    // The line under the form is a hint, so a failed fetch just leaves it out.
    const refreshUsage = useCallback(() => {
        api.aiUsage().then(setUsage, () => setUsage(null));
    }, []);
    useEffect(refreshUsage, [refreshUsage]);

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        const q = question.trim();
        if (!q || asking) return;
        setAsking(true);
        setError(null);
        setLive({ question: q, text: '', searching: false });
        try {
            const result = await askQueued(userId, q, conversationId, (p) =>
                setLive((l) =>
                    l &&
                    (p.type === 'tool'
                        ? // A search starts a new step; text written before it is not the answer.
                          { ...l, text: '', searching: true }
                        : { ...l, text: l.text + p.text, searching: false }),
                ),
            );
            setTurns((ts) => [...ts, { question: q, result }]);
            setConversationId(result.conversation_id);
            setQuestion('');
        } catch (err) {
            // A conversation that is gone (404) cannot be continued; the next question starts a new one.
            if (err instanceof ApiError && err.status === 404) setConversationId(null);
            setError(err instanceof ApiError ? err.message : statusMessage(0));
        } finally {
            setAsking(false);
            setLive(null);
            refreshUsage();
        }
    };

    const startOver = () => {
        setTurns([]);
        setConversationId(null);
        setError(null);
        setQuestion('');
    };

    return (
        <section className="mt-4 rounded-2xl border border-zinc-200 bg-white p-3 shadow-sm dark:border-zinc-800 dark:bg-zinc-900">
            {turns.map((turn, i) => (
                <div key={i} className="mb-3 border-b border-zinc-100 px-1 pb-3 dark:border-zinc-800">
                    <p className="text-sm font-medium text-zinc-900 dark:text-zinc-100">{turn.question}</p>
                    <Answer result={turn.result} />
                </div>
            ))}

            {live && (
                <div className="mb-3 border-b border-zinc-100 px-1 pb-3 dark:border-zinc-800" aria-live="polite">
                    <p className="text-sm font-medium text-zinc-900 dark:text-zinc-100">{live.question}</p>
                    {live.text && !live.searching ? (
                        <p className="mt-1 text-sm leading-6 whitespace-pre-line text-zinc-700 dark:text-zinc-200">
                            {live.text}
                            <span className="ml-0.5 inline-block h-4 w-1.5 animate-pulse bg-indigo-400 align-middle" />
                        </p>
                    ) : (
                        <p className="mt-1 text-sm text-zinc-500">
                            {live.searching ? 'AI가 북마크를 검색하는 중이에요' : 'AI가 생각하는 중이에요'}
                        </p>
                    )}
                </div>
            )}

            <form onSubmit={submit} className="flex items-center gap-2">
                <MessageCircleQuestion className="ml-1 size-5 shrink-0 text-indigo-500" aria-hidden="true" />
                <input
                    type="text"
                    value={question}
                    onChange={(e) => setQuestion(e.target.value)}
                    maxLength={500}
                    placeholder={
                        turns.length > 0
                            ? '이어서 물어보기 (예: 두 번째 글은 무슨 내용이야?)'
                            : '내 북마크에 물어보기 (예: 큐 재시도 설정을 다룬 글이 있었나?)'
                    }
                    aria-label="내 북마크에 질문"
                    className="min-w-0 flex-1 bg-transparent py-1.5 text-sm outline-none placeholder:text-zinc-400"
                />
                {turns.length > 0 && (
                    <button
                        type="button"
                        onClick={startOver}
                        disabled={asking}
                        className="inline-flex items-center gap-1 rounded-xl px-2 py-1.5 text-sm text-zinc-500 hover:bg-zinc-100 disabled:opacity-50 dark:hover:bg-zinc-800"
                    >
                        <RotateCcw className="size-4" aria-hidden="true" />새 대화
                    </button>
                )}
                <button
                    type="submit"
                    disabled={asking || !question.trim()}
                    className="inline-flex items-center gap-1.5 rounded-xl bg-indigo-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50"
                >
                    {asking ? <Spinner className="size-4" /> : <Send className="size-4" aria-hidden="true" />}
                    묻기
                </button>
            </form>

            {usage && (
                <p className={`mt-2 px-1 text-xs ${usage.used >= usage.limit ? 'text-red-600 dark:text-red-400' : 'text-zinc-400'}`}>
                    최근 24시간 AI 사용량 {usage.used.toLocaleString()} / {usage.limit.toLocaleString()} 토큰
                </p>
            )}

            {error && !asking && (
                <p role="alert" className="mt-3 px-1 text-sm text-red-600 dark:text-red-400">
                    {error}
                </p>
            )}
        </section>
    );
}

function Answer({ result }: { result: AskAnswer }) {
    const byId = new Map(result.sources.map((s) => [s.id, s]));
    // "[#12]" becomes a small link to that bookmark when it is one of the sources.
    const parts = result.answer.split(/(\[#\d+\])/);

    return (
        <div className="mt-1">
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
