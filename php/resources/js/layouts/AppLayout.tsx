import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { ToastProvider } from '../components/Toast';

export function AppLayout({ children }: { children: ReactNode }) {
    return (
        <ToastProvider>
            <Head title="Markly" />
            {children}
        </ToastProvider>
    );
}
