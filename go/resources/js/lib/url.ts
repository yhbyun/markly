/** Returns the normalized URL if it is an absolute http(s) URL, otherwise null. */
export function safeHttpUrl(value: string | null | undefined): string | null {
    if (!value) return null;
    const trimmed = value.trim();
    if (!trimmed) return null;
    try {
        const url = new URL(trimmed);
        if (url.protocol !== 'http:' && url.protocol !== 'https:') return null;
        return url.href;
    } catch {
        return null;
    }
}

/** Image source safe to render: an absolute http(s) URL or a same-origin `/thumbnails/` path. */
export function safeImageUrl(value: string | null | undefined): string | null {
    const trimmed = value?.trim();
    if (trimmed && /^\/thumbnails\/[A-Za-z0-9_-]+\.jpg$/.test(trimmed)) return trimmed;
    return safeHttpUrl(trimmed);
}

export function isHttpUrl(value: string | null | undefined): boolean {
    return safeHttpUrl(value) !== null;
}

/** Hostname without a leading "www.", or the raw input when it cannot be parsed. */
export function getDomain(value: string): string {
    try {
        return new URL(value).hostname.replace(/^www\./, '');
    } catch {
        return value;
    }
}

/** Builds an absolute share link from a server-provided relative path like "/s/<token>". */
export function buildShareLink(shareUrl: string, origin: string = window.location.origin): string | null {
    if (!shareUrl.startsWith('/') || shareUrl.startsWith('//')) return null;
    return `${origin}${shareUrl}`;
}
