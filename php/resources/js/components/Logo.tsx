import { Bookmark } from 'lucide-react';

export function Logo({ className = '' }: { className?: string }) {
    return (
        <span className={`inline-flex items-center gap-2 font-bold tracking-tight ${className}`}>
            <span className="flex size-8 items-center justify-center rounded-lg bg-linear-to-br from-indigo-500 to-indigo-700 text-white shadow-sm">
                <Bookmark className="size-4 fill-current" aria-hidden="true" />
            </span>
            <span className="text-lg">Markly</span>
        </span>
    );
}
