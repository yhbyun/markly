import { router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

type Fields = { email: string; password: string; name: string };

function firstError(errors: Record<string, unknown> | undefined): string | null {
    const first = errors ? Object.values(errors)[0] : undefined;
    return typeof first === 'string' ? first : Array.isArray(first) && typeof first[0] === 'string' ? first[0] : null;
}

/** Login/signup form state: posts to the session endpoints, which redirect on success. */
export function useAuthForm(action: '/login' | '/signup') {
    const form = useForm<Fields>({ email: '', password: '', name: '' });
    const page = usePage<{ errors?: Record<string, unknown> }>();
    const [googleBusy, setGoogleBusy] = useState(false);
    const [localError, setLocalError] = useState<string | null>(null);

    return {
        email: form.data.email,
        setEmail: (value: string) => form.setData('email', value),
        password: form.data.password,
        setPassword: (value: string) => form.setData('password', value),
        name: form.data.name,
        setName: (value: string) => form.setData('name', value),
        busy: form.processing || googleBusy,
        error: localError ?? firstError(form.errors) ?? firstError(page.props.errors),
        setError: setLocalError,
        submit: () => {
            setLocalError(null);
            form.transform((data) => ({ ...data, email: data.email.trim(), name: data.name.trim() || null }));
            form.post(action, { onError: () => form.reset('password') });
        },
        google: (credential: string) => {
            setLocalError(null);
            router.post(
                '/auth/google',
                { credential },
                { onStart: () => setGoogleBusy(true), onFinish: () => setGoogleBusy(false) },
            );
        },
    };
}
