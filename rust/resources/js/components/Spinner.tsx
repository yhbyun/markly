import { Loader2 } from 'lucide-react';

export function Spinner({ className = 'size-5' }: { className?: string }) {
    return <Loader2 aria-hidden="true" className={`animate-spin ${className}`} />;
}

export function FullPageSpinner() {
    return (
        <div
            className="flex min-h-dvh items-center justify-center text-zinc-400"
            role="status"
            aria-label="불러오는 중"
        >
            <Spinner className="size-7" />
        </div>
    );
}
