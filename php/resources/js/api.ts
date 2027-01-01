import { echo, echoIsConfigured } from '@laravel/echo-react';

/** 'none' = legacy bookmark (thumbnail from og:image, if any); otherwise the server screenshot state. */
export type ThumbnailStatus = 'none' | 'pending' | 'ready' | 'failed';

export interface Bookmark {
    id: number;
    url: string;
    title: string | null;
    description: string | null;
    /** Absolute legacy og:image URL or a same-origin `/thumbnails/<file>.jpg` screenshot. */
    thumbnailUrl: string | null;
    thumbnailStatus: ThumbnailStatus;
    faviconUrl: string | null;
    tags: string[];
    isFavorite: boolean;
    isPublic: boolean;
    shareUrl: string | null;
    /** AI summary of the page; null until the user asks for one, and cleared when the URL changes. */
    summary: string | null;
    summarizedAt: string | null;
    /** Background AI analysis (summary and tag suggestions) of the current URL. */
    aiStatus: 'none' | 'pending' | 'ready' | 'failed';
    /** Tags the model suggested that the bookmark doesn't have yet. */
    suggestedTags: string[];
    createdAt: string;
    updatedAt: string;
}

/** Shape of the bookmark returned by the public share endpoint (owner-only fields may be absent). */
export type PublicBookmark = Pick<Bookmark, 'url' | 'title' | 'description' | 'thumbnailUrl' | 'faviconUrl'> &
    Partial<Pick<Bookmark, 'tags' | 'createdAt' | 'thumbnailStatus'>>;

export interface BookmarkList {
    items: Bookmark[];
    /** Matching bookmarks in all pages. */
    total: number;
    /** Pass back as `cursor` for the next page; null on the last page. */
    nextCursor: string | null;
}

export interface TagCount {
    name: string;
    count: number;
}



export interface AskSource {
    id: number;
    title: string;
    url: string;
}

/** An answer from your own bookmarks; `sources` are the bookmarks it cites as [#id]. */
export interface AskAnswer {
    answer: string;
    sources: AskSource[];
    conversation_id: string;
}

/** Tokens spent on AI in the last 24 hours, and how many the user may spend. */
export interface AiUsage {
    used: number;
    limit: number;
}

/** A personal access token for an MCP client. The plain token comes back only from `createToken`. */
export interface AccessToken {
    id: number;
    name: string;
    lastUsedAt: string | null;
    createdAt: string;
}

export interface CreatedAccessToken extends AccessToken {
    plainTextToken: string;
}

export interface PageMeta {
    url: string;
    title: string | null;
    description: string | null;
    thumbnailUrl: string | null;
    faviconUrl: string | null;
}

export interface CreateBookmarkInput {
    url: string;
    title?: string;
    description?: string;
    faviconUrl?: string;
    tags?: string[];
    isFavorite?: boolean;
}

export interface UpdateBookmarkInput {
    url?: string;
    title?: string;
    description?: string;
    /** '' or null clears the stored value. */
    faviconUrl?: string | null;
    tags?: string[];
    isFavorite?: boolean;
    isPublic?: boolean;
}

export interface BookmarkQuery {
    q?: string;
    tag?: string;
    favorite?: boolean;
    /** `nextCursor` of the previous page. */
    cursor?: string;
    limit?: number;
}

export class ApiError extends Error {
    readonly status: number;
    constructor(status: number, message: string) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
    }
}

type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

const NETWORK_ERROR = '네트워크 연결을 확인해주세요';

/** Fallback messages when the server did not send a usable `{error}` body. */
export function statusMessage(status: number): string {
    switch (status) {
        case 0:
            return NETWORK_ERROR;
        case 400:
            return '잘못된 요청입니다';
        case 401:
            return '로그인이 필요합니다';
        case 403:
            return '권한이 없습니다';
        case 404:
            return '찾을 수 없습니다';
        case 419:
            return '세션이 만료되었습니다. 새로고침해주세요';
        case 409:
            return '이미 존재하거나 충돌이 발생했습니다';
        case 413:
            return '요청 데이터가 너무 큽니다';
        case 415:
            return '지원하지 않는 요청 형식입니다';
        case 429:
            return '요청이 너무 많습니다. 잠시 후 다시 시도해주세요';
        default:
            return status >= 500 ? '서버 오류가 발생했습니다' : `요청에 실패했습니다 (${status})`;
    }
}

let unauthorizedHandler: (() => void) | null = null;

/** Registers a callback fired when a non-auth API request returns 401 (session expired). */
export function setUnauthorizedHandler(handler: (() => void) | null): void {
    unauthorizedHandler = handler;
}

/** What {@link askStream} reports while the answer is being written. */
export type AskProgress = { type: 'tool'; name: string } | { type: 'delta'; text: string };

/**
 * Asks with `Accept: text/event-stream` and reads the server-sent events as they arrive:
 * "tool" and "delta" go to onProgress, "done" resolves with the whole answer, and "error"
 * rejects. Input and auth problems still come back as a plain JSON error before the stream.
 */
export async function askStream(
    question: string,
    conversationId: string | null,
    onProgress: (progress: AskProgress) => void,
): Promise<AskAnswer> {
    const headers: Record<string, string> = { Accept: 'text/event-stream', 'Content-Type': 'application/json' };
    const xsrf = readCookie('XSRF-TOKEN');
    if (xsrf) headers['X-XSRF-TOKEN'] = xsrf;

    let res: Response;
    try {
        res = await fetch('/api/ask', {
            method: 'POST',
            credentials: 'include',
            headers,
            body: JSON.stringify({ question, conversation_id: conversationId }),
        });
    } catch {
        throw new ApiError(0, NETWORK_ERROR);
    }
    if (res.status === 401 || res.status === 419) unauthorizedHandler?.();
    if (!res.ok || !res.body) {
        let data: unknown = null;
        try {
            data = await res.json();
        } catch {
            data = null;
        }
        throw new ApiError(res.status, errorMessage(res.status, data));
    }

    const reader = res.body.pipeThrough(new TextDecoderStream()).getReader();
    let buffer = '';
    for (;;) {
        let chunk: ReadableStreamReadResult<string>;
        try {
            chunk = await reader.read();
        } catch {
            throw new ApiError(0, NETWORK_ERROR);
        }
        if (chunk.done) break;
        buffer += chunk.value.replace(/\r\n/g, '\n');

        // Events end with a blank line; anything after the last one waits for the next chunk.
        let end: number;
        while ((end = buffer.indexOf('\n\n')) >= 0) {
            const block = buffer.slice(0, end);
            buffer = buffer.slice(end + 2);
            let name = 'message';
            let data = '';
            for (const line of block.split('\n')) {
                if (line.startsWith('event:')) name = line.slice(6).trim();
                else if (line.startsWith('data:')) data += line.slice(5).trimStart();
            }
            if (name === 'tool') onProgress({ type: 'tool', name: JSON.parse(data).name });
            else if (name === 'delta') onProgress({ type: 'delta', text: JSON.parse(data).text });
            else if (name === 'done') return JSON.parse(data) as AskAnswer;
            else if (name === 'error') throw new ApiError(502, JSON.parse(data).message);
        }
    }
    throw new ApiError(502, 'AI의 답이 중간에 끊겼습니다. 다시 시도해주세요');
}

/** How long a queued answer may go without an event before the page gives up on it. */
const QUEUED_SILENCE_MS = 60_000;

type AskUpdate = { ask_id: string } & (
    | { type: 'tool'; name: string }
    | { type: 'delta'; text: string }
    | { type: 'done'; sources: AskSource[]; conversation_id: string }
    | { type: 'error'; message: string }
);

/** A v4 UUID. crypto.randomUUID needs a secure context; getRandomValues doesn't. */
function uuid(): string {
    const b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
}

/**
 * Asks for an answer written by a queue worker, which broadcasts it on the user's channel as
 * "AskUpdate" events: the same tool / delta / done / error steps as {@link askStream}. The page
 * picks the ask id and listens before it asks, so no event can come before it knows the id.
 * Without a live socket it asks with server-sent events instead.
 */
export async function askQueued(
    userId: number,
    question: string,
    conversationId: string | null,
    onProgress: (progress: AskProgress) => void,
): Promise<AskAnswer> {
    if (!echoIsConfigured() || echo().connectionStatus() !== 'connected') {
        return askStream(question, conversationId, onProgress);
    }

    const askId = uuid();
    const channel = echo().private(`users.${userId}`);
    let listener: ((e: AskUpdate) => void) | undefined;
    let timer: number | undefined;

    const answered = new Promise<AskAnswer>((resolve, reject) => {
        // The worker sends the text in pieces and done without it: the answer is the text after the last search.
        let text = '';
        const wait = () => {
            window.clearTimeout(timer);
            timer = window.setTimeout(() => reject(new ApiError(504, 'AI의 답이 오지 않았습니다. 다시 시도해주세요')), QUEUED_SILENCE_MS);
        };
        wait();
        listener = (e) => {
            if (e.ask_id !== askId) return; // another tab's question
            wait();
            if (e.type === 'tool') {
                text = '';
                onProgress({ type: 'tool', name: e.name });
            } else if (e.type === 'delta') {
                text += e.text;
                onProgress({ type: 'delta', text: e.text });
            } else if (e.type === 'done') {
                resolve({ answer: text.trim(), sources: e.sources, conversation_id: e.conversation_id });
            } else {
                reject(new ApiError(502, e.message));
            }
        };
        channel.listen('AskUpdate', listener);
    });

    try {
        await request('POST', '/api/ask/queued', { question, conversation_id: conversationId, ask_id: askId });
        return await answered;
    } finally {
        window.clearTimeout(timer);
        if (listener) channel.stopListening('AskUpdate', listener);
    }
}

/** Turns the Monday digest mail on or off for the signed-in user. */
export async function setWeeklyDigest(enabled: boolean): Promise<boolean> {
    const { weeklyDigest } = await request<{ weeklyDigest: boolean }>('PATCH', '/api/digest', { enabled });
    return weeklyDigest;
}

export async function request<T>(method: Method, path: string, body?: unknown): Promise<T> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    const init: RequestInit = { method, credentials: 'include', headers };
    if (method !== 'GET') {
        // The server requires a JSON content type on every mutating request (CSRF mitigation).
        headers['Content-Type'] = 'application/json';
        const xsrf = readCookie('XSRF-TOKEN');
        if (xsrf) headers['X-XSRF-TOKEN'] = xsrf;
        // The server leaves this tab out when it broadcasts the change to the user's other tabs.
        const socket = echoIsConfigured() ? echo().socketId() : undefined;
        if (socket) headers['X-Socket-ID'] = socket;
        init.body = JSON.stringify(body ?? {});
    }

    let res: Response;
    try {
        res = await fetch(path, init);
    } catch {
        throw new ApiError(0, NETWORK_ERROR);
    }

    if (res.status === 401 || res.status === 419) unauthorizedHandler?.();

    if (res.status === 204) return undefined as T;

    const text = await res.text();
    let data: unknown = null;
    if (text) {
        try {
            data = JSON.parse(text);
        } catch {
            data = null;
        }
    }

    if (!res.ok) {
        throw new ApiError(res.status, errorMessage(res.status, data));
    }
    return data as T;
}

function readCookie(name: string): string | null {
    const match = document.cookie.split('; ').find((part) => part.startsWith(`${name}=`));
    return match ? decodeURIComponent(match.slice(name.length + 1)) : null;
}

/** Laravel sends `{message}` (validation adds `errors`: the first field's first message is shown). */
function errorMessage(status: number, data: unknown): string {
    if (status === 429 || status >= 500) return statusMessage(status);
    if (data && typeof data === 'object') {
        const body = data as { message?: unknown; errors?: Record<string, unknown> };
        const first = body.errors ? Object.values(body.errors)[0] : undefined;
        if (Array.isArray(first) && typeof first[0] === 'string') return first[0];
        if (typeof body.message === 'string' && body.message.trim() && status !== 401) return body.message;
    }
    return statusMessage(status);
}

function toQueryString(query: BookmarkQuery): string {
    const params = new URLSearchParams();
    if (query.q) params.set('q', query.q);
    if (query.tag) params.set('tag', query.tag);
    if (query.favorite) params.set('favorite', '1');
    if (query.cursor) params.set('cursor', query.cursor);
    if (query.limit) params.set('limit', String(query.limit));
    const qs = params.toString();
    return qs ? `?${qs}` : '';
}

export const api = {
    listBookmarks: (query: BookmarkQuery) => request<BookmarkList>('GET', `/api/bookmarks${toQueryString(query)}`),
    getBookmark: (id: number) => request<Bookmark>('GET', `/api/bookmarks/${id}`),
    createBookmark: (input: CreateBookmarkInput) => request<Bookmark>('POST', '/api/bookmarks', input),
    updateBookmark: (id: number, input: UpdateBookmarkInput) =>
        request<Bookmark>('PATCH', `/api/bookmarks/${id}`, input),
    deleteBookmark: (id: number) => request<void>('DELETE', `/api/bookmarks/${id}`),
    /** Queue a fresh page screenshot; returns the bookmark with thumbnailStatus 'pending'. */
    retryScreenshot: (id: number) => request<Bookmark>('POST', `/api/bookmarks/${id}/screenshot`),
    /** Queue a fresh summary and tag suggestions; returns the bookmark with aiStatus 'pending'. */
    analyze: (id: number) => request<Bookmark>('POST', `/api/bookmarks/${id}/analysis`),
    /** Close the suggestion chips. */
    dismissSuggestions: (id: number) => request<Bookmark>('DELETE', `/api/bookmarks/${id}/suggested-tags`),

    /** Ask the AI a question about your bookmarks. */
    ask: (question: string, conversationId: string | null = null) =>
        request<AskAnswer>('POST', '/api/ask', { question, conversation_id: conversationId }),

    aiUsage: () => request<AiUsage>('GET', '/api/ai/usage'),
    tags: () => request<TagCount[]>('GET', '/api/tags'),
    meta: (url: string) => request<PageMeta>('POST', '/api/meta', { url }),

    /** Tokens for MCP clients such as Claude Code. */
    tokens: () => request<AccessToken[]>('GET', '/api/tokens'),
    createToken: (name: string) => request<CreatedAccessToken>('POST', '/api/tokens', { name }),
    deleteToken: (id: number) => request<void>('DELETE', `/api/tokens/${id}`),

    /** The Slack incoming webhook the weekly digest also goes to. */
    connectSlack: (webhookUrl: string) =>
        request<{ slackConnected: boolean }>('PUT', '/api/slack', { webhook_url: webhookUrl }),
    disconnectSlack: () => request<{ slackConnected: boolean }>('DELETE', '/api/slack'),
    testSlack: () => request<void>('POST', '/api/slack/test'),
};
