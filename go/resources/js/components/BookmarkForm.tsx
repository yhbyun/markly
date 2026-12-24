import { useRef, useState, type FormEvent, type ReactNode } from 'react';
import { Camera, Globe2, Link2, Star } from 'lucide-react';
import { api, ApiError, type Bookmark } from '../api';
import { safeHttpUrl } from '../lib/url';
import { Spinner } from './Spinner';
import { TagInput } from './TagInput';

const MAX_DESCRIPTION = 500;

export interface BookmarkFormValues {
    url: string;
    title: string;
    description: string;
    faviconUrl: string;
    tags: string[];
    isFavorite: boolean;
    isPublic: boolean;
}

interface BookmarkFormProps {
    /** Present in edit mode. */
    initial?: Bookmark;
    tagSuggestions?: string[];
    onSubmit: (values: BookmarkFormValues) => Promise<void>;
    onCancel: () => void;
    /** Edit mode: queue a fresh screenshot of the saved URL. */
    onRecapture?: () => Promise<void>;
}

const inputCls =
    'w-full rounded-xl border border-zinc-200 bg-white px-3.5 py-2.5 text-sm outline-none transition placeholder:text-zinc-400 focus:border-indigo-500 focus:ring-2 focus:ring-indigo-500/20 dark:border-zinc-700 dark:bg-zinc-950';
const labelCls = 'mb-1.5 block text-sm font-medium text-zinc-700 dark:text-zinc-300';

function Toggle({
    checked,
    onChange,
    label,
    description,
    icon,
}: {
    checked: boolean;
    onChange: (v: boolean) => void;
    label: string;
    description?: string;
    icon: ReactNode;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            onClick={() => onChange(!checked)}
            className="flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left ring-1 ring-zinc-200 hover:bg-zinc-50 dark:ring-zinc-700 dark:hover:bg-zinc-800/60"
        >
            <span className="text-zinc-500">{icon}</span>
            <span className="flex-1">
                <span className="block text-sm font-medium">{label}</span>
                {description && <span className="block text-xs text-zinc-500">{description}</span>}
            </span>
            <span
                aria-hidden="true"
                className={`relative h-6 w-10 shrink-0 rounded-full transition-colors ${checked ? 'bg-indigo-600' : 'bg-zinc-300 dark:bg-zinc-600'}`}
            >
                <span
                    className={`absolute top-0.5 left-0.5 size-5 rounded-full bg-white shadow transition-transform ${checked ? 'translate-x-4' : ''}`}
                />
            </span>
        </button>
    );
}

export function BookmarkForm({ initial, tagSuggestions = [], onSubmit, onCancel, onRecapture }: BookmarkFormProps) {
    const editing = !!initial;
    const [values, setValues] = useState<BookmarkFormValues>(() => ({
        url: initial?.url ?? '',
        title: initial?.title ?? '',
        description: initial?.description ?? '',
        faviconUrl: initial?.faviconUrl ?? '',
        tags: initial?.tags ?? [],
        isFavorite: initial?.isFavorite ?? false,
        isPublic: initial?.isPublic ?? false,
    }));
    const [metaLoading, setMetaLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [submitting, setSubmitting] = useState(false);
    const [recapture, setRecapture] = useState<'idle' | 'busy' | 'queued' | 'error'>('idle');
    const initialUrl = initial ? safeHttpUrl(initial.url) : null;
    /** URL whose metadata was successfully applied to the form. */
    const lastFetched = useRef<string | null>(initialUrl);
    /** URL of the most recent metadata request still in flight. */
    const latestRequested = useRef<string | null>(null);
    const valuesRef = useRef(values);
    valuesRef.current = values;

    const set = <K extends keyof BookmarkFormValues>(key: K, value: BookmarkFormValues[K]) =>
        setValues((v) => ({ ...v, [key]: value }));

    const fetchMeta = async (raw: string) => {
        const url = safeHttpUrl(raw);
        if (!url || url === lastFetched.current || url === latestRequested.current) return;
        if (initial && url === initialUrl) {
            // Back to the saved URL: restore its favicon instead of re-fetching.
            lastFetched.current = url;
            setValues((v) => ({ ...v, faviconUrl: initial.faviconUrl ?? '' }));
            return;
        }
        latestRequested.current = url;
        setMetaLoading(true);
        try {
            const meta = await api.meta(url);
            // Only the latest URL may fill fields.
            if (latestRequested.current !== url || safeHttpUrl(valuesRef.current.url) !== url) return;
            lastFetched.current = url;
            setValues((v) => ({
                ...v,
                // Never overwrite text the user typed.
                title: v.title.trim() ? v.title : (meta.title ?? ''),
                description: v.description.trim() ? v.description : (meta.description ?? '').slice(0, MAX_DESCRIPTION),
                // The favicon belongs to the page, so a new URL replaces it.
                faviconUrl: safeHttpUrl(meta.faviconUrl) ?? '',
            }));
        } catch {
            // Metadata is best-effort; the user can still fill fields manually.
        } finally {
            if (latestRequested.current === url) {
                latestRequested.current = null;
                setMetaLoading(false);
            }
        }
    };

    const handleSubmit = async (e: FormEvent) => {
        e.preventDefault();
        setError(null);
        const url = safeHttpUrl(values.url);
        if (!url) {
            setError('http:// 또는 https:// 로 시작하는 올바른 URL을 입력해 주세요.');
            return;
        }
        const title = values.title.trim();
        if (editing && !title) {
            setError('제목을 입력해 주세요.');
            return;
        }
        // A favicon fetched for a previous URL must not stick to a new one.
        const staleFavicon = url !== initialUrl && url !== lastFetched.current;
        setSubmitting(true);
        try {
            await onSubmit({
                ...values,
                url,
                title,
                description: values.description.trim(),
                ...(staleFavicon ? { faviconUrl: '' } : {}),
            });
        } catch (err) {
            setError(err instanceof ApiError ? err.message : '저장하지 못했어요. 잠시 후 다시 시도해 주세요.');
            setSubmitting(false);
        }
    };

    // The button re-shoots the saved URL; with an unsaved URL edit it would capture the wrong page.
    const urlEdited = editing && safeHttpUrl(values.url) !== initialUrl;

    const requestRecapture = async () => {
        if (!onRecapture) return;
        setRecapture('busy');
        try {
            await onRecapture();
            setRecapture('queued');
        } catch {
            setRecapture('error');
        }
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4" noValidate>
            <div>
                <label htmlFor="bm-url" className={labelCls}>
                    URL
                </label>
                <div className="relative">
                    <input
                        id="bm-url"
                        data-autofocus={editing ? undefined : true}
                        type="url"
                        inputMode="url"
                        autoComplete="off"
                        autoCapitalize="none"
                        required
                        placeholder="https://example.com"
                        value={values.url}
                        onChange={(e) => set('url', e.target.value)}
                        onBlur={(e) => void fetchMeta(e.target.value)}
                        onPaste={(e) => {
                            const pasted = e.clipboardData.getData('text');
                            if (pasted) window.setTimeout(() => void fetchMeta(valuesRef.current.url), 0);
                        }}
                        className={`${inputCls} pr-10`}
                    />
                    {metaLoading && (
                        <span
                            className="absolute inset-y-0 right-3 flex items-center text-indigo-500"
                            role="status"
                            aria-label="페이지 정보를 불러오는 중"
                        >
                            <Spinner className="size-4" />
                        </span>
                    )}
                </div>
                {metaLoading && <p className="mt-1.5 text-xs text-zinc-500">페이지 정보를 불러오는 중…</p>}
            </div>

            <div className="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-xl bg-zinc-50 px-3.5 py-2.5 text-xs text-zinc-600 dark:bg-zinc-800/60 dark:text-zinc-400">
                <Camera className="size-4 shrink-0" aria-hidden="true" />
                <p className="flex-1">
                    {recapture === 'queued'
                        ? '스크린샷을 다시 찍고 있어요. 잠시 후 카드에 반영돼요.'
                        : urlEdited
                          ? 'URL을 바꾸면 저장할 때 새 스크린샷을 찍어요.'
                          : recapture === 'error'
                            ? '스크린샷 요청에 실패했어요. 잠시 후 다시 시도해 주세요.'
                            : '저장하면 페이지 스크린샷이 썸네일로 생성됩니다.'}
                </p>
                {editing && onRecapture && (
                    <button
                        type="button"
                        onClick={() => void requestRecapture()}
                        disabled={recapture === 'busy' || recapture === 'queued' || urlEdited}
                        title={urlEdited ? 'URL을 바꾸면 저장할 때 새 스크린샷을 찍어요.' : undefined}
                        className="inline-flex items-center gap-1.5 rounded-lg bg-white px-2.5 py-1.5 font-medium text-zinc-700 ring-1 ring-zinc-200 hover:bg-zinc-100 disabled:opacity-50 dark:bg-zinc-900 dark:text-zinc-200 dark:ring-zinc-700 dark:hover:bg-zinc-800"
                    >
                        {recapture === 'busy' && <Spinner className="size-3.5" />}
                        스크린샷 다시 찍기
                    </button>
                )}
            </div>

            <div>
                <label htmlFor="bm-title" className={labelCls}>
                    제목
                </label>
                <input
                    id="bm-title"
                    type="text"
                    required={editing}
                    maxLength={300}
                    placeholder={editing ? '' : '비워두면 페이지 제목을 사용해요'}
                    value={values.title}
                    onChange={(e) => set('title', e.target.value)}
                    className={inputCls}
                />
            </div>

            <div>
                <label htmlFor="bm-desc" className={labelCls}>
                    설명
                </label>
                <textarea
                    id="bm-desc"
                    rows={3}
                    maxLength={MAX_DESCRIPTION}
                    value={values.description}
                    onChange={(e) => set('description', e.target.value.slice(0, MAX_DESCRIPTION))}
                    className={`${inputCls} resize-none`}
                    placeholder="짧은 메모를 남겨보세요"
                />
                <p className="mt-1 text-right text-xs text-zinc-500">
                    {values.description.length}/{MAX_DESCRIPTION}
                </p>
            </div>

            <div>
                <label htmlFor="bm-tags" className={labelCls}>
                    태그
                </label>
                <TagInput
                    id="bm-tags"
                    value={values.tags}
                    onChange={(tags) => set('tags', tags)}
                    suggestions={tagSuggestions}
                />
            </div>

            <div className="space-y-2">
                <Toggle
                    checked={values.isFavorite}
                    onChange={(v) => set('isFavorite', v)}
                    label="즐겨찾기"
                    icon={<Star className={`size-4 ${values.isFavorite ? 'fill-amber-400 text-amber-400' : ''}`} />}
                />
                {editing && (
                    <Toggle
                        checked={values.isPublic}
                        onChange={(v) => set('isPublic', v)}
                        label="공개 공유"
                        description="링크가 있는 누구나 이 북마크를 볼 수 있어요"
                        icon={values.isPublic ? <Link2 className="size-4" /> : <Globe2 className="size-4" />}
                    />
                )}
            </div>

            {error && (
                <p
                    role="alert"
                    className="rounded-xl bg-rose-50 px-3.5 py-2.5 text-sm text-rose-700 dark:bg-rose-500/10 dark:text-rose-400"
                >
                    {error}
                </p>
            )}

            <div className="flex gap-2 pt-1 sm:justify-end">
                <button
                    type="button"
                    onClick={onCancel}
                    disabled={submitting}
                    className="flex-1 disabled:opacity-50 rounded-xl px-4 py-2.5 text-sm font-medium text-zinc-700 ring-1 ring-zinc-200 hover:bg-zinc-50 sm:flex-none dark:text-zinc-300 dark:ring-zinc-700 dark:hover:bg-zinc-800"
                >
                    취소
                </button>
                <button
                    type="submit"
                    disabled={submitting}
                    className="inline-flex flex-1 items-center justify-center gap-2 rounded-xl bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-60 sm:flex-none"
                >
                    {submitting && <Spinner className="size-4" />}
                    {editing ? '저장' : '추가'}
                </button>
            </div>
        </form>
    );
}
