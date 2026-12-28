import { useState } from 'react';
import { Camera, Globe, Pencil, RotateCw, Share2, Sparkles, Star, Tags, Trash2, Link2, X } from 'lucide-react';
import type { PublicBookmark, TagSuggestion } from '../api';
import { getDomain, safeHttpUrl } from '../lib/url';
import { Thumbnail } from './Thumbnail';

type CardBookmark = PublicBookmark & Partial<{ isFavorite: boolean; isPublic: boolean; summary: string | null }>;

export interface BookmarkCardActions {
    onToggleFavorite: () => void;
    onShare: () => void;
    onEdit: () => void;
    onDelete: () => void;
    /** Re-queue the page screenshot (shown when the last capture failed). The button is disabled until it settles. */
    onRetryScreenshot?: () => void | Promise<void>;
    /** Ask for an AI summary of the page. The button spins until the promise settles. */
    onSummarize?: () => Promise<void>;
    /** Ask for AI tag suggestions. The card shows them until one is picked or they are dismissed. */
    onSuggestTags?: () => Promise<TagSuggestion[]>;
    /** Add one suggested tag to the bookmark. */
    onAddTag?: (name: string) => Promise<void>;
}

interface BookmarkCardProps {
    bookmark: CardBookmark;
    /** Omit for a read-only card (e.g. the public share page). */
    actions?: BookmarkCardActions;
    onTagClick?: (tag: string) => void;
    activeTag?: string | null;
}

function Favicon({ src }: { src: string | null }) {
    const [failed, setFailed] = useState(false);
    if (!src || failed) return <Globe className="size-4 shrink-0 text-zinc-400" aria-hidden="true" />;
    return (
        <img
            src={src}
            alt=""
            width={16}
            height={16}
            loading="lazy"
            referrerPolicy="no-referrer"
            onError={() => setFailed(true)}
            className="size-4 shrink-0 rounded-sm"
        />
    );
}

/** Screenshot state of the card image. Read-only cards (share page) show a plain placeholder while not ready. */
function CardThumbnail({
    bookmark,
    onRetry,
    interactive,
}: {
    bookmark: CardBookmark;
    onRetry?: () => void | Promise<void>;
    interactive: boolean;
}) {
    const [retrying, setRetrying] = useState(false);
    const status = bookmark.thumbnailStatus;
    const retry = () => {
        if (!onRetry || retrying) return;
        setRetrying(true);
        void Promise.resolve()
            .then(onRetry)
            .catch(() => {})
            .finally(() => setRetrying(false));
    };
    if (status === 'pending' && interactive) {
        return (
            <div
                role="status"
                className="relative flex aspect-video animate-pulse flex-col items-center justify-center gap-2 bg-zinc-200 text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400"
            >
                <Camera className="size-6" aria-hidden="true" />
                <span className="text-xs font-medium">스크린샷 생성 중…</span>
            </div>
        );
    }
    if (status === 'pending' || status === 'failed') {
        return (
            <div className="relative">
                <Thumbnail src={null} pageUrl={bookmark.url} />
                {status === 'failed' && onRetry && (
                    <button
                        type="button"
                        onClick={retry}
                        disabled={retrying}
                        className="absolute right-2 bottom-2 z-10 inline-flex items-center gap-1 rounded-lg bg-black/55 px-2.5 py-1 text-xs font-medium text-white backdrop-blur-sm hover:bg-black/70 disabled:opacity-60"
                    >
                        <RotateCw className={`size-3.5 ${retrying ? 'animate-spin' : ''}`} aria-hidden="true" />
                        다시 시도
                    </button>
                )}
            </div>
        );
    }
    return <Thumbnail src={bookmark.thumbnailUrl} pageUrl={bookmark.url} />;
}

const actionBtn =
    'rounded-lg p-2 text-zinc-500 transition-colors hover:bg-zinc-100 hover:text-zinc-800 dark:text-zinc-400 dark:hover:bg-zinc-800 dark:hover:text-zinc-100';

export function BookmarkCard({ bookmark, actions, onTagClick, activeTag }: BookmarkCardProps) {
    const [summarizing, setSummarizing] = useState(false);
    const summarize = () => {
        if (!actions?.onSummarize || summarizing) return;
        setSummarizing(true);
        void actions
            .onSummarize()
            .catch(() => {})
            .finally(() => setSummarizing(false));
    };
    const [suggesting, setSuggesting] = useState(false);
    const [suggestions, setSuggestions] = useState<TagSuggestion[] | null>(null);
    const suggestTags = () => {
        if (!actions?.onSuggestTags || suggesting) return;
        setSuggesting(true);
        void actions
            .onSuggestTags()
            .then(setSuggestions)
            .catch(() => {})
            .finally(() => setSuggesting(false));
    };
    const addTag = (name: string) => {
        if (!actions?.onAddTag) return;
        void actions
            .onAddTag(name)
            .then(() => setSuggestions((prev) => (prev ? prev.filter((s) => s.name !== name) : prev)))
            .catch(() => {});
    };
    const href = safeHttpUrl(bookmark.url);
    const domain = getDomain(bookmark.url);
    const title = bookmark.title?.trim() || domain;
    const tags = bookmark.tags ?? [];

    const titleNode = href ? (
        <a
            href={href}
            target="_blank"
            rel="noopener noreferrer"
            className="after:absolute after:inset-0 after:content-[''] hover:text-indigo-600 focus-visible:outline-none dark:hover:text-indigo-400"
        >
            {title}
        </a>
    ) : (
        <span>{title}</span>
    );

    return (
        <article className="group relative flex flex-col overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-zinc-200/80 transition-shadow focus-within:ring-2 focus-within:ring-indigo-500/60 hover:shadow-md dark:bg-zinc-900 dark:ring-zinc-800">
            <CardThumbnail bookmark={bookmark} onRetry={actions?.onRetryScreenshot} interactive={!!actions} />

            <div className="flex flex-1 flex-col gap-2 p-4">
                <div className="flex items-center gap-1.5 text-xs text-zinc-500 dark:text-zinc-400">
                    <Favicon src={safeHttpUrl(bookmark.faviconUrl)} />
                    <span className="truncate">{domain}</span>
                    {bookmark.isPublic && (
                        <span className="ml-auto inline-flex shrink-0 items-center gap-0.5 rounded-md bg-emerald-50 px-1.5 py-0.5 text-[11px] font-medium text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-400">
                            <Link2 className="size-3" aria-hidden="true" />
                            공개
                        </span>
                    )}
                </div>

                <h3 className="line-clamp-2 font-semibold leading-snug break-words">{titleNode}</h3>

                {bookmark.description && (
                    <p className="line-clamp-2 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                        {bookmark.description}
                    </p>
                )}

                {bookmark.summary && (
                    <div className="rounded-lg bg-indigo-50/70 px-3 py-2 text-sm leading-relaxed text-zinc-700 dark:bg-indigo-500/10 dark:text-zinc-300">
                        <span className="mb-0.5 flex items-center gap-1 text-[11px] font-medium text-indigo-600 dark:text-indigo-400">
                            <Sparkles className="size-3" aria-hidden="true" />
                            AI 요약
                        </span>
                        <p className="line-clamp-4">{bookmark.summary}</p>
                    </div>
                )}

                {suggestions && (
                    <div className="relative z-10 flex flex-wrap items-center gap-1.5 text-xs" aria-label="AI 태그 추천">
                        <span className="flex items-center gap-1 font-medium text-indigo-600 dark:text-indigo-400">
                            <Tags className="size-3" aria-hidden="true" />
                            {suggestions.length > 0 ? '추천 태그' : '추천할 태그가 없어요'}
                        </span>
                        {suggestions.map((s) => (
                            <button
                                key={s.name}
                                type="button"
                                onClick={() => addTag(s.name)}
                                title={s.existing ? '이미 쓰는 태그' : '새 태그'}
                                className={`rounded-md px-2 py-0.5 font-medium transition-colors ${
                                    s.existing
                                        ? 'bg-indigo-50 text-indigo-700 hover:bg-indigo-100 dark:bg-indigo-500/15 dark:text-indigo-300'
                                        : 'border border-dashed border-indigo-300 text-indigo-700 hover:bg-indigo-50 dark:border-indigo-500/40 dark:text-indigo-300'
                                }`}
                            >
                                +#{s.name}
                            </button>
                        ))}
                        <button
                            type="button"
                            onClick={() => setSuggestions(null)}
                            className="rounded-md p-0.5 text-zinc-400 hover:text-zinc-700 dark:hover:text-zinc-200"
                            aria-label="추천 닫기"
                            title="추천 닫기"
                        >
                            <X className="size-3.5" aria-hidden="true" />
                        </button>
                    </div>
                )}

                {tags.length > 0 && (
                    <ul className="relative z-10 mt-auto flex flex-wrap gap-1.5 pt-1" aria-label="태그">
                        {tags.map((tag) => (
                            <li key={tag}>
                                {onTagClick ? (
                                    <button
                                        type="button"
                                        onClick={() => onTagClick(tag)}
                                        aria-pressed={activeTag === tag}
                                        className={`rounded-md px-2 py-0.5 text-xs font-medium transition-colors ${
                                            activeTag === tag
                                                ? 'bg-indigo-600 text-white'
                                                : 'bg-zinc-100 text-zinc-600 hover:bg-indigo-50 hover:text-indigo-700 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:bg-indigo-500/15 dark:hover:text-indigo-300'
                                        }`}
                                    >
                                        #{tag}
                                    </button>
                                ) : (
                                    <span className="rounded-md bg-zinc-100 px-2 py-0.5 text-xs font-medium text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">
                                        #{tag}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            {actions && (
                <div className="relative z-10 flex items-center justify-between border-t border-zinc-100 px-2 py-1 dark:border-zinc-800">
                    <button
                        type="button"
                        onClick={actions.onToggleFavorite}
                        className={`${actionBtn} ${bookmark.isFavorite ? 'text-amber-500 hover:text-amber-600 dark:text-amber-400' : ''}`}
                        aria-pressed={!!bookmark.isFavorite}
                        aria-label={bookmark.isFavorite ? '즐겨찾기 해제' : '즐겨찾기'}
                        title={bookmark.isFavorite ? '즐겨찾기 해제' : '즐겨찾기'}
                    >
                        <Star className={`size-4 ${bookmark.isFavorite ? 'fill-current' : ''}`} aria-hidden="true" />
                    </button>
                    <div className="flex items-center">
                        {actions.onSummarize && (
                            <button
                                type="button"
                                onClick={summarize}
                                disabled={summarizing}
                                className={`${actionBtn} disabled:opacity-60`}
                                aria-label={bookmark.summary ? 'AI 요약 다시 만들기' : 'AI 요약'}
                                title={bookmark.summary ? 'AI 요약 다시 만들기' : 'AI 요약'}
                            >
                                <Sparkles className={`size-4 ${summarizing ? 'animate-pulse' : ''}`} aria-hidden="true" />
                            </button>
                        )}
                        {actions.onSuggestTags && (
                            <button
                                type="button"
                                onClick={suggestTags}
                                disabled={suggesting}
                                className={`${actionBtn} disabled:opacity-60`}
                                aria-label="AI 태그 추천"
                                title="AI 태그 추천"
                            >
                                <Tags className={`size-4 ${suggesting ? 'animate-pulse' : ''}`} aria-hidden="true" />
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={actions.onShare}
                            className={actionBtn}
                            aria-label="공유"
                            title="공유"
                        >
                            <Share2 className="size-4" aria-hidden="true" />
                        </button>
                        <button
                            type="button"
                            onClick={actions.onEdit}
                            className={actionBtn}
                            aria-label="수정"
                            title="수정"
                        >
                            <Pencil className="size-4" aria-hidden="true" />
                        </button>
                        <button
                            type="button"
                            onClick={actions.onDelete}
                            className={`${actionBtn} hover:bg-rose-50 hover:text-rose-600 dark:hover:bg-rose-500/10 dark:hover:text-rose-400`}
                            aria-label="삭제"
                            title="삭제"
                        >
                            <Trash2 className="size-4" aria-hidden="true" />
                        </button>
                    </div>
                </div>
            )}
        </article>
    );
}

export function BookmarkCardSkeleton() {
    return (
        <div
            className="overflow-hidden rounded-xl bg-white shadow-sm ring-1 ring-zinc-200/80 dark:bg-zinc-900 dark:ring-zinc-800"
            aria-hidden="true"
        >
            <div className="aspect-video animate-pulse bg-zinc-200 dark:bg-zinc-800" />
            <div className="space-y-3 p-4">
                <div className="h-3 w-1/3 animate-pulse rounded bg-zinc-200 dark:bg-zinc-800" />
                <div className="h-4 w-5/6 animate-pulse rounded bg-zinc-200 dark:bg-zinc-800" />
                <div className="h-3 w-full animate-pulse rounded bg-zinc-200 dark:bg-zinc-800" />
                <div className="flex gap-1.5">
                    <div className="h-5 w-12 animate-pulse rounded bg-zinc-200 dark:bg-zinc-800" />
                    <div className="h-5 w-16 animate-pulse rounded bg-zinc-200 dark:bg-zinc-800" />
                </div>
            </div>
        </div>
    );
}
