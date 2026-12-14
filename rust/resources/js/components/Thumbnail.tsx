import { useState } from 'react';
import { getDomain, safeImageUrl } from '../lib/url';

const GRADIENTS = [
    'from-indigo-500 to-violet-500',
    'from-sky-500 to-indigo-500',
    'from-emerald-500 to-teal-500',
    'from-amber-500 to-rose-500',
    'from-fuchsia-500 to-pink-500',
    'from-cyan-500 to-blue-500',
] as const;

function hash(value: string): number {
    let h = 0;
    for (let i = 0; i < value.length; i++) h = (h * 31 + value.charCodeAt(i)) | 0;
    return Math.abs(h);
}

interface ThumbnailProps {
    src: string | null | undefined;
    pageUrl: string;
    className?: string;
}

/** 16:9 thumbnail that falls back to a gradient placeholder with the domain initial. */
export function Thumbnail({ src, pageUrl, className = '' }: ThumbnailProps) {
    const safeSrc = safeImageUrl(src);
    const [failedSrc, setFailedSrc] = useState<string | null>(null);
    const domain = getDomain(pageUrl);

    if (safeSrc && failedSrc !== safeSrc) {
        return (
            <div className={`aspect-video overflow-hidden bg-zinc-100 dark:bg-zinc-800 ${className}`}>
                <img
                    src={safeSrc}
                    alt=""
                    loading="lazy"
                    decoding="async"
                    referrerPolicy="no-referrer"
                    onError={() => setFailedSrc(safeSrc)}
                    className="size-full object-cover"
                />
            </div>
        );
    }

    const initial = (domain.match(/[\p{L}\p{N}]/u)?.[0] ?? '?').toUpperCase();
    return (
        <div
            data-testid="thumbnail-placeholder"
            aria-hidden="true"
            className={`flex aspect-video items-center justify-center bg-linear-to-br ${GRADIENTS[hash(domain) % GRADIENTS.length]} ${className}`}
        >
            <span className="text-4xl font-bold text-white/90 drop-shadow-sm">{initial}</span>
        </div>
    );
}
