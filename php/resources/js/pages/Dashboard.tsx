import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { BookmarkPlus, Plus, Search, SearchX, Star, X } from 'lucide-react';
import { api, ApiError, setUnauthorizedHandler, type Bookmark, type TagCount } from '../api';
import { router, usePage } from '@inertiajs/react';
import type { SharedProps } from '../types';
import { AppLayout } from '../layouts/AppLayout';
import { BookmarkCard, BookmarkCardSkeleton } from '../components/BookmarkCard';
import { AskPanel } from '../components/AskPanel';
import { BookmarkForm, type BookmarkFormValues } from '../components/BookmarkForm';
import { ConfirmDialog } from '../components/ConfirmDialog';
import { LiveUpdates } from '../components/LiveUpdates';
import { Logo } from '../components/Logo';
import { McpTokensDialog } from '../components/McpTokensDialog';
import { SlackDialog } from '../components/SlackDialog';
import { Modal } from '../components/Modal';
import { Spinner } from '../components/Spinner';
import { useToast } from '../components/Toast';
import { UserMenu } from '../components/UserMenu';
import { buildShareLink } from '../lib/url';
import { useDebouncedValue } from '../lib/useDebouncedValue';

const PAGE_SIZE = 24;

type FormState = { mode: 'create' } | { mode: 'edit'; bookmark: Bookmark } | null;
type ConfirmState = { kind: 'delete'; bookmark: Bookmark } | { kind: 'share'; bookmark: Bookmark } | null;

function errorMessage(err: unknown, fallback: string): string {
    return err instanceof ApiError ? err.message : fallback;
}

export default function Dashboard() {
    const user = usePage<SharedProps>().props.auth.user;
    const toast = useToast();
    const logout = () => router.post('/logout');

    // Session expired mid-use: send the user to the login page.
    useEffect(() => {
        setUnauthorizedHandler(() => {
            toast.show('로그인이 만료되었습니다', 'error');
            router.visit('/login');
        });
        return () => setUnauthorizedHandler(null);
    }, [toast]);

    const [searchText, setSearchText] = useState('');
    const q = useDebouncedValue(searchText.trim(), 300);
    const [tag, setTag] = useState<string | null>(null);
    const [favoriteOnly, setFavoriteOnly] = useState(false);

    const [items, setItems] = useState<Bookmark[]>([]);
    const [total, setTotal] = useState(0);
    const [nextCursor, setNextCursor] = useState<string | null>(null);
    const itemsRef = useRef(items);
    itemsRef.current = items;
    const [status, setStatus] = useState<'loading' | 'ready' | 'error'>('loading');
    const [loadingMore, setLoadingMore] = useState(false);
    /** Set when a page fails to load, so scrolling doesn't retry in a loop; the button still works. */
    const [autoLoadPaused, setAutoLoadPaused] = useState(false);
    const sentinel = useRef<HTMLDivElement>(null);
    const [tags, setTags] = useState<TagCount[]>([]);

    const [form, setForm] = useState<FormState>(null);
    const [confirm, setConfirm] = useState<ConfirmState>(null);
    const [formBusy, setFormBusy] = useState(false);
    const [mcpOpen, setMcpOpen] = useState(false);
    const [slackOpen, setSlackOpen] = useState(false);
    const requestId = useRef(0);
    /** Counts BookmarkProcessed events; processedAt holds the count when each bookmark last had one. */
    const processedSeq = useRef(0);
    const processedAt = useRef(new Map<number, number>());
    /** Latest favorite request per bookmark id; older responses are ignored. */
    const favoriteSeq = useRef(new Map<number, number>());

    const loadFirstPage = useCallback(async () => {
        const id = ++requestId.current;
        const since = processedSeq.current;
        setStatus('loading');
        try {
            const res = await api.listBookmarks({
                q,
                tag: tag ?? undefined,
                favorite: favoriteOnly,
                limit: PAGE_SIZE,
            });
            if (id !== requestId.current) return;
            setItems(res.items);
            setTotal(res.total);
            setNextCursor(res.nextCursor);
            setAutoLoadPaused(false);
            setStatus('ready');
            refreshProcessedSince(since, res.items);
        } catch {
            if (id === requestId.current) setStatus('error');
        }
    }, [q, tag, favoriteOnly]);

    const loadTags = useCallback(async () => {
        try {
            setTags(await api.tags());
        } catch {
            // Tag chips are auxiliary; keep the previous list on failure.
        }
    }, []);

    useEffect(() => {
        void loadFirstPage();
    }, [loadFirstPage]);

    useEffect(() => {
        void loadTags();
    }, [loadTags]);

    const loadMore = async () => {
        if (!nextCursor) return;
        const id = requestId.current;
        const since = processedSeq.current;
        setLoadingMore(true);
        try {
            const res = await api.listBookmarks({
                q,
                tag: tag ?? undefined,
                favorite: favoriteOnly,
                // The cursor points after the last item loaded: deleting or adding items doesn't shift it.
                cursor: nextCursor,
                limit: PAGE_SIZE,
            });
            if (id !== requestId.current) return;
            setItems((prev) => {
                const seen = new Set(prev.map((b) => b.id));
                return [...prev, ...res.items.filter((b) => !seen.has(b.id))];
            });
            setTotal(res.total);
            setNextCursor(res.nextCursor);
            refreshProcessedSince(since, res.items);
        } catch (err) {
            setAutoLoadPaused(true);
            toast.show(errorMessage(err, '더 불러오지 못했어요.'), 'error');
        } finally {
            setLoadingMore(false);
        }
    };
    const loadMoreRef = useRef(loadMore);
    loadMoreRef.current = loadMore;

    // Infinite scroll: load the next page when the sentinel below the list comes near the viewport.
    // The observer is rebuilt after each page, and a new observer reports at once, so a page that
    // doesn't fill the screen loads the next one too.
    useEffect(() => {
        const el = sentinel.current;
        if (!el || nextCursor === null || loadingMore || autoLoadPaused) return;
        const observer = new IntersectionObserver(
            (entries) => {
                if (entries.some((e) => e.isIntersecting)) void loadMoreRef.current();
            },
            { rootMargin: '400px 0px' },
        );
        observer.observe(el);
        return () => observer.disconnect();
    }, [nextCursor, loadingMore, autoLoadPaused, status]);

    /**
     * Per-bookmark version, bumped whenever we learn newer state for it (edit, retry, replace).
     * A fetch that started before a bump is stale and its response is dropped.
     */
    const thumbVersion = useRef(new Map<number, number>());
    const versionOf = (id: number) => thumbVersion.current.get(id) ?? 0;
    const bumpVersion = (id: number) => thumbVersion.current.set(id, versionOf(id) + 1);

    /** Merge only the fields the queue workers fill in; other fields may have local edits in flight. */
    const mergeThumbnails = useCallback((updates: Bookmark[]) => {
        const byId = new Map(updates.map((u) => [u.id, u]));
        setItems((prev) =>
            prev.map((b) => {
                const u = byId.get(b.id);
                // A response for an older URL (edited meanwhile) must not end the pending state.
                if (!u || u.url !== b.url) return b;
                return {
                    ...b,
                    thumbnailUrl: u.thumbnailUrl,
                    thumbnailStatus: u.thumbnailStatus,
                    summary: u.summary,
                    summarizedAt: u.summarizedAt,
                    aiStatus: u.aiStatus,
                    suggestedTags: u.suggestedTags,
                };
            }),
        );
    }, []);

    /** Fetch a bookmark again and take the fields the queue workers fill in. */
    const refreshProcessed = async (id: number) => {
        const version = versionOf(id);
        try {
            const fresh = await api.getBookmark(id);
            if (versionOf(id) === version) mergeThumbnails([fresh]);
        } catch (err) {
            // Deleted elsewhere: drop it from the list.
            if (versionOf(id) === version && err instanceof ApiError && err.status === 404) removeItem(id);
        }
    };

    /** A worker finished this bookmark's screenshot or analysis. */
    const syncProcessed = (id: number) => {
        processedAt.current.set(id, ++processedSeq.current);
        if (itemsRef.current.some((b) => b.id === id)) void refreshProcessed(id);
    };

    /**
     * A page of the list was requested before some workers finished and arrived after: those
     * bookmarks came back still pending, and their event was handled before they were in the list.
     */
    const refreshProcessedSince = (since: number, loaded: Bookmark[]) => {
        for (const b of loaded) {
            if ((processedAt.current.get(b.id) ?? 0) > since) void refreshProcessed(b.id);
        }
    };

    /** Events broadcast while the socket was down are gone: ask about everything still pending. */
    const syncAfterReconnect = () => {
        for (const b of itemsRef.current) {
            if (b.thumbnailStatus === 'pending' || b.aiStatus === 'pending') void refreshProcessed(b.id);
        }
        void loadTags();
    };

    const retryScreenshot = async (id: number) => {
        bumpVersion(id);
        try {
            const queued = await api.retryScreenshot(id);
            // A fetch that started while the request was in flight predates this answer.
            bumpVersion(id);
            mergeThumbnails([queued]);
        } catch (err) {
            toast.show(errorMessage(err, '스크린샷을 다시 요청하지 못했어요.'), 'error');
            throw err;
        }
    };

    const analyze = async (id: number) => {
        try {
            replaceItem(await api.analyze(id));
        } catch (err) {
            toast.show(errorMessage(err, 'AI 분석을 시작하지 못했어요.'), 'error');
            throw err;
        }
    };

    const dismissSuggestions = async (id: number) => {
        try {
            replaceItem(await api.dismissSuggestions(id));
        } catch (err) {
            toast.show(errorMessage(err, '추천을 닫지 못했어요.'), 'error');
        }
    };

    const addTag = async (bookmark: Bookmark, name: string) => {
        try {
            const updated = await api.updateBookmark(bookmark.id, { tags: [...bookmark.tags, name] });
            // Adding a tag never removes one, so the card still matches any active filter.
            replaceItem(updated);
            void loadTags();
        } catch (err) {
            toast.show(errorMessage(err, '태그를 추가하지 못했어요.'), 'error');
            throw err;
        }
    };

    const knownTags = useMemo(() => new Set(tags.map((t) => t.name)), [tags]);

    const replaceItem = (updated: Bookmark) => {
        bumpVersion(updated.id);
        setItems((prev) => prev.map((b) => (b.id === updated.id ? updated : b)));
    };

    const setFavorite = (id: number, isFavorite: boolean) =>
        setItems((prev) => prev.map((b) => (b.id === id ? { ...b, isFavorite } : b)));

    const removeItem = (id: number) => {
        if (!itemsRef.current.some((b) => b.id === id)) return;
        setItems((prev) => prev.filter((b) => b.id !== id));
        setTotal((t) => Math.max(0, t - 1));
    };

    /** Unfiltered, the list is every bookmark, newest first, so a new one goes on top. */
    const unfiltered = !q && !tag && !favoriteOnly;

    /** Another tab added or edited this bookmark: fetch it and show the new state. */
    const syncSaved = async (id: number) => {
        const version = versionOf(id);
        void loadTags();
        try {
            const fresh = await api.getBookmark(id);
            // Something newer about it arrived while the request was in flight.
            if (versionOf(id) !== version) return;
            if (itemsRef.current.some((b) => b.id === id)) {
                replaceItem(fresh);
            } else if (unfiltered) {
                bumpVersion(id);
                setItems((prev) => [fresh, ...prev.filter((b) => b.id !== id)]);
                setTotal((t) => t + 1);
            }
        } catch (err) {
            // Deleted again before we asked.
            if (err instanceof ApiError && err.status === 404) removeItem(id);
        }
    };

    /** Another tab deleted this bookmark. */
    const syncDeleted = (id: number) => {
        bumpVersion(id);
        removeItem(id);
        void loadTags();
    };

    const toggleFavorite = async (bookmark: Bookmark) => {
        const id = bookmark.id;
        const previous = bookmark.isFavorite;
        const next = !previous;
        const seq = (favoriteSeq.current.get(id) ?? 0) + 1;
        favoriteSeq.current.set(id, seq);
        const listId = requestId.current;
        const filtered = favoriteOnly;
        setFavorite(id, next);
        try {
            const updated = await api.updateBookmark(id, { isFavorite: next });
            if (favoriteSeq.current.get(id) !== seq) return;
            if (filtered && !updated.isFavorite && listId === requestId.current) removeItem(id);
            else setFavorite(id, updated.isFavorite);
        } catch (err) {
            if (favoriteSeq.current.get(id) !== seq) return;
            setFavorite(id, previous);
            toast.show(errorMessage(err, '즐겨찾기를 변경하지 못했어요.'), 'error');
        }
    };

    const shareLink = async (bookmark: Bookmark) => {
        const link = bookmark.shareUrl ? buildShareLink(bookmark.shareUrl) : null;
        if (!link) {
            toast.show('공유 링크를 만들지 못했어요.', 'error');
            return;
        }
        if (typeof navigator.share === 'function') {
            try {
                await navigator.share({ title: bookmark.title ?? 'Markly', url: link });
                return;
            } catch (err) {
                if (err instanceof DOMException && err.name === 'AbortError') return;
                // Fall through to clipboard (e.g. share not allowed without user activation).
            }
        }
        const copy = async () => {
            await navigator.clipboard.writeText(link);
            toast.show('공유 링크를 복사했어요.', 'success');
        };
        try {
            await copy();
        } catch (err) {
            if (err instanceof DOMException && err.name === 'NotAllowedError') {
                // User activation was lost across an await; a fresh click on the toast button restores it.
                toast.show('공유 링크가 준비됐어요.', 'info', {
                    label: '복사',
                    onClick: () => void copy().catch(() => toast.show(`링크: ${link}`, 'info')),
                });
            } else {
                toast.show(`링크: ${link}`, 'info');
            }
        }
    };

    const requestShare = (bookmark: Bookmark) => {
        if (bookmark.isPublic && bookmark.shareUrl) void shareLink(bookmark);
        else setConfirm({ kind: 'share', bookmark });
    };

    const makePublicAndShare = async (bookmark: Bookmark) => {
        try {
            const updated = await api.updateBookmark(bookmark.id, { isPublic: true });
            replaceItem(updated);
            setConfirm(null);
            await shareLink(updated);
        } catch (err) {
            setConfirm(null);
            toast.show(errorMessage(err, '공개 설정을 변경하지 못했어요.'), 'error');
        }
    };

    const deleteBookmark = async (bookmark: Bookmark) => {
        try {
            await api.deleteBookmark(bookmark.id);
            removeItem(bookmark.id);
            setConfirm(null);
            toast.show('북마크를 삭제했어요.', 'success');
            void loadTags();
        } catch (err) {
            setConfirm(null);
            toast.show(errorMessage(err, '삭제하지 못했어요.'), 'error');
        }
    };

    const submitForm = async (values: BookmarkFormValues) => {
        setFormBusy(true);
        try {
            await saveForm(values);
        } finally {
            setFormBusy(false);
        }
    };

    const saveForm = async (values: BookmarkFormValues) => {
        if (form?.mode === 'edit') {
            const updated = await api.updateBookmark(form.bookmark.id, {
                url: values.url,
                title: values.title,
                description: values.description,
                faviconUrl: values.faviconUrl || null,
                tags: values.tags,
                isFavorite: values.isFavorite,
                isPublic: values.isPublic,
            });
            // Ignore any in-flight favorite toggle; the saved form is the newest state.
            favoriteSeq.current.set(updated.id, (favoriteSeq.current.get(updated.id) ?? 0) + 1);
            bumpVersion(updated.id);
            // With a filter active the edit may change whether the item still matches,
            // and the loaded pages would no longer match the filter: refetch from the server instead.
            if (q || tag || favoriteOnly) void loadFirstPage();
            else replaceItem(updated);
            toast.show('북마크를 수정했어요.', 'success');
        } else {
            await api.createBookmark({
                url: values.url,
                ...(values.title ? { title: values.title } : {}),
                ...(values.description ? { description: values.description } : {}),
                ...(values.faviconUrl ? { faviconUrl: values.faviconUrl } : {}),
                tags: values.tags,
                isFavorite: values.isFavorite,
            });
            toast.show('북마크를 추가했어요.', 'success');
            void loadFirstPage();
        }
        setForm(null);
        void loadTags();
    };

    const selectTag = (name: string) => setTag((current) => (current === name ? null : name));
    const hasFilters = !!q || !!tag || favoriteOnly;
    const resetFilters = () => {
        setSearchText('');
        setTag(null);
        setFavoriteOnly(false);
    };

    if (!user) return null;

    return (
        <div className="min-h-dvh pb-[calc(6rem+env(safe-area-inset-bottom))] sm:pb-12">
            <LiveUpdates
                userId={user.id}
                onSaved={(id) => void syncSaved(id)}
                onDeleted={syncDeleted}
                onProcessed={syncProcessed}
                onReconnected={syncAfterReconnect}
            />
            <header className="sticky top-0 z-30 border-b border-zinc-200/70 bg-white/80 pt-[env(safe-area-inset-top)] backdrop-blur-md dark:border-zinc-800/70 dark:bg-zinc-950/80">
                <div className="mx-auto flex h-16 max-w-7xl items-center gap-3 px-4 sm:px-6">
                    <Logo />
                    <div className="ml-auto flex items-center gap-3">
                        <button
                            type="button"
                            onClick={() => setForm({ mode: 'create' })}
                            className="hidden items-center gap-1.5 rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 sm:inline-flex"
                        >
                            <Plus className="size-4" aria-hidden="true" />
                            북마크 추가
                        </button>
                        <UserMenu
                            user={user}
                            onLogout={logout}
                            onOpenMcp={() => setMcpOpen(true)}
                            onOpenSlack={() => setSlackOpen(true)}
                        />
                    </div>
                </div>
            </header>

            <main className="mx-auto max-w-7xl px-4 pt-5 sm:px-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <div className="relative flex-1">
                        <Search
                            className="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-zinc-400"
                            aria-hidden="true"
                        />
                        <input
                            type="search"
                            value={searchText}
                            onChange={(e) => setSearchText(e.target.value)}
                            placeholder="제목, 설명, URL 검색"
                            aria-label="북마크 검색"
                            enterKeyHint="search"
                            className="w-full rounded-xl border border-zinc-200 bg-white py-2.5 pr-10 pl-10 text-sm shadow-sm outline-none transition placeholder:text-zinc-400 focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 dark:border-zinc-800 dark:bg-zinc-900 [&::-webkit-search-cancel-button]:hidden"
                        />
                        {searchText && (
                            <button
                                type="button"
                                onClick={() => setSearchText('')}
                                className="absolute top-1/2 right-2 -translate-y-1/2 rounded-lg p-1.5 text-zinc-400 hover:text-zinc-600 dark:hover:text-zinc-200"
                                aria-label="검색어 지우기"
                            >
                                <X className="size-4" aria-hidden="true" />
                            </button>
                        )}
                    </div>
                    <div
                        className="inline-flex shrink-0 self-start rounded-xl bg-zinc-100 p-1 sm:self-auto dark:bg-zinc-900"
                        role="group"
                        aria-label="보기 필터"
                    >
                        {[
                            { label: '전체', value: false },
                            { label: '즐겨찾기', value: true },
                        ].map((opt) => (
                            <button
                                key={opt.label}
                                type="button"
                                aria-pressed={favoriteOnly === opt.value}
                                onClick={() => setFavoriteOnly(opt.value)}
                                className={`inline-flex items-center gap-1 rounded-lg px-3.5 py-1.5 text-sm font-medium transition ${
                                    favoriteOnly === opt.value
                                        ? 'bg-white text-zinc-900 shadow-sm dark:bg-zinc-700 dark:text-white'
                                        : 'text-zinc-500 hover:text-zinc-800 dark:hover:text-zinc-200'
                                }`}
                            >
                                {opt.value && <Star className="size-3.5" aria-hidden="true" />}
                                {opt.label}
                            </button>
                        ))}
                    </div>
                </div>

                <AskPanel userId={user.id} />

                {(tags.length > 0 || tag) && (
                    <div className="-mx-4 mt-4 sm:-mx-6">
                        <ul
                            className="scrollbar-none flex gap-2 overflow-x-auto px-4 pb-1 sm:px-6"
                            aria-label="태그 필터"
                        >
                            {tag && !tags.some((t) => t.name === tag) && (
                                <li className="shrink-0">
                                    <TagChip name={tag} active onClick={() => setTag(null)} />
                                </li>
                            )}
                            {tags.map((t) => (
                                <li key={t.name} className="shrink-0">
                                    <TagChip
                                        name={t.name}
                                        count={t.count}
                                        active={tag === t.name}
                                        onClick={() => selectTag(t.name)}
                                    />
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                <div className="mt-5 flex items-center justify-between text-sm text-zinc-500">
                    <span aria-live="polite">{status === 'ready' ? `북마크 ${total}개` : ' '}</span>
                    {hasFilters && (
                        <button
                            type="button"
                            onClick={resetFilters}
                            className="font-medium text-indigo-600 hover:underline dark:text-indigo-400"
                        >
                            필터 초기화
                        </button>
                    )}
                </div>

                <section className="mt-3" aria-busy={status === 'loading'}>
                    {status === 'loading' && (
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                            {Array.from({ length: 8 }, (_, i) => (
                                <BookmarkCardSkeleton key={i} />
                            ))}
                        </div>
                    )}

                    {status === 'error' && (
                        <div className="flex flex-col items-center rounded-2xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
                            <p className="font-semibold">북마크를 불러오지 못했어요</p>
                            <p className="mt-1 text-sm text-zinc-500">네트워크 상태를 확인하고 다시 시도해 주세요.</p>
                            <button
                                type="button"
                                onClick={() => void loadFirstPage()}
                                className="mt-5 rounded-xl px-4 py-2 text-sm font-medium ring-1 ring-zinc-300 hover:bg-zinc-100 dark:ring-zinc-700 dark:hover:bg-zinc-800"
                            >
                                다시 시도
                            </button>
                        </div>
                    )}

                    {status === 'ready' && items.length === 0 && (
                        <div className="flex flex-col items-center rounded-2xl border border-dashed border-zinc-300 px-6 py-16 text-center dark:border-zinc-700">
                            <span className="flex size-14 items-center justify-center rounded-2xl bg-indigo-50 text-indigo-600 dark:bg-indigo-500/10 dark:text-indigo-400">
                                {hasFilters ? (
                                    <SearchX className="size-7" aria-hidden="true" />
                                ) : (
                                    <BookmarkPlus className="size-7" aria-hidden="true" />
                                )}
                            </span>
                            <p className="mt-4 font-semibold">
                                {hasFilters ? '조건에 맞는 북마크가 없어요' : '아직 저장한 북마크가 없어요'}
                            </p>
                            <p className="mt-1 text-sm text-zinc-500">
                                {hasFilters
                                    ? '다른 검색어나 태그로 찾아보세요.'
                                    : '마음에 드는 웹페이지를 저장해 보세요.'}
                            </p>
                            {hasFilters ? (
                                <button
                                    type="button"
                                    onClick={resetFilters}
                                    className="mt-5 rounded-xl px-4 py-2 text-sm font-medium ring-1 ring-zinc-300 hover:bg-zinc-100 dark:ring-zinc-700 dark:hover:bg-zinc-800"
                                >
                                    필터 초기화
                                </button>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => setForm({ mode: 'create' })}
                                    className="mt-5 inline-flex items-center gap-1.5 rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700"
                                >
                                    <Plus className="size-4" aria-hidden="true" />
                                    첫 북마크 추가하기
                                </button>
                            )}
                        </div>
                    )}

                    {status === 'ready' && items.length > 0 && (
                        <>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                                {items.map((b) => (
                                    <BookmarkCard
                                        key={b.id}
                                        bookmark={b}
                                        activeTag={tag}
                                        knownTags={knownTags}
                                        onTagClick={selectTag}
                                        actions={{
                                            onToggleFavorite: () => void toggleFavorite(b),
                                            onShare: () => requestShare(b),
                                            onEdit: () => setForm({ mode: 'edit', bookmark: b }),
                                            onDelete: () => setConfirm({ kind: 'delete', bookmark: b }),
                                            onRetryScreenshot: () => retryScreenshot(b.id).catch(() => {}),
                                            onAnalyze: () => analyze(b.id),
                                            onAddTag: (name) => addTag(b, name),
                                            onDismissSuggestions: () => void dismissSuggestions(b.id),
                                        }}
                                    />
                                ))}
                            </div>
                            {nextCursor !== null && (
                                <div ref={sentinel} className="mt-8 flex justify-center">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setAutoLoadPaused(false);
                                            void loadMore();
                                        }}
                                        disabled={loadingMore}
                                        className="inline-flex items-center gap-2 rounded-xl bg-white px-6 py-2.5 text-sm font-medium shadow-sm ring-1 ring-zinc-200 hover:bg-zinc-50 disabled:opacity-60 dark:bg-zinc-900 dark:ring-zinc-800 dark:hover:bg-zinc-800"
                                    >
                                        {loadingMore && <Spinner className="size-4" />}
                                        더 보기
                                    </button>
                                </div>
                            )}
                        </>
                    )}
                </section>
            </main>

            <button
                type="button"
                onClick={() => setForm({ mode: 'create' })}
                className="fixed right-5 bottom-[calc(1.25rem+env(safe-area-inset-bottom))] z-30 flex size-14 items-center justify-center rounded-full bg-indigo-600 text-white shadow-lg shadow-indigo-600/30 transition active:scale-95 sm:hidden"
                aria-label="북마크 추가"
            >
                <Plus className="size-6" aria-hidden="true" />
            </button>

            <Modal
                open={form !== null}
                onClose={() => setForm(null)}
                busy={formBusy}
                title={form?.mode === 'edit' ? '북마크 수정' : '북마크 추가'}
            >
                {form && (
                    <BookmarkForm
                        key={form.mode === 'edit' ? form.bookmark.id : 'new'}
                        initial={form.mode === 'edit' ? form.bookmark : undefined}
                        tagSuggestions={tags.map((t) => t.name)}
                        onSubmit={submitForm}
                        onCancel={() => setForm(null)}
                        onRecapture={form.mode === 'edit' ? () => retryScreenshot(form.bookmark.id) : undefined}
                    />
                )}
            </Modal>

            <McpTokensDialog open={mcpOpen} onClose={() => setMcpOpen(false)} />
            <SlackDialog open={slackOpen} onClose={() => setSlackOpen(false)} connected={user.slackConnected} />

            <ConfirmDialog
                open={confirm?.kind === 'delete'}
                title="북마크 삭제"
                message="이 북마크를 삭제할까요? 삭제한 북마크는 되돌릴 수 없어요."
                confirmLabel="삭제"
                danger
                onCancel={() => setConfirm(null)}
                onConfirm={() => (confirm ? deleteBookmark(confirm.bookmark) : undefined)}
            />
            <ConfirmDialog
                open={confirm?.kind === 'share'}
                title="공개 링크 만들기"
                message="이 북마크를 공개로 전환하면 링크가 있는 누구나 볼 수 있어요. 공개하고 공유할까요?"
                confirmLabel="공개하고 공유"
                onCancel={() => setConfirm(null)}
                onConfirm={() => (confirm ? makePublicAndShare(confirm.bookmark) : undefined)}
            />
        </div>
    );
}

function TagChip({
    name,
    count,
    active,
    onClick,
}: {
    name: string;
    count?: number;
    active: boolean;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={active}
            className={`inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-sm font-medium whitespace-nowrap transition ${
                active
                    ? 'bg-indigo-600 text-white shadow-sm'
                    : 'bg-white text-zinc-700 ring-1 ring-zinc-200 hover:bg-zinc-50 dark:bg-zinc-900 dark:text-zinc-300 dark:ring-zinc-800 dark:hover:bg-zinc-800'
            }`}
        >
            #{name}
            {count !== undefined && (
                <span className={`text-xs ${active ? 'text-indigo-100' : 'text-zinc-400'}`}>{count}</span>
            )}
            {active && count === undefined && <X className="size-3.5" aria-hidden="true" />}
        </button>
    );
}

Dashboard.layout = (page: React.ReactNode) => <AppLayout>{page}</AppLayout>;
