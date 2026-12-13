import { Link } from '@inertiajs/react';
import { type FormEvent } from 'react';
import { useAuthForm } from '../lib/useAuthForm';
import { AuthShell, authInputCls } from '../components/AuthShell';
import { GoogleButton } from '../components/GoogleButton';
import { Spinner } from '../components/Spinner';

export default function Login() {
    const { email, setEmail, password, setPassword, error, busy, submit, google } = useAuthForm('/login');

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        submit();
    };

    return (
        <AuthShell title="로그인" subtitle="다시 오신 걸 환영해요!">
            <form onSubmit={handleSubmit} className="space-y-4">
                <div>
                    <label htmlFor="email" className="mb-1.5 block text-sm font-medium">
                        이메일
                    </label>
                    <input
                        id="email"
                        type="email"
                        autoComplete="email"
                        required
                        value={email}
                        onChange={(e) => setEmail(e.target.value)}
                        className={authInputCls}
                        placeholder="you@example.com"
                    />
                </div>
                <div>
                    <label htmlFor="password" className="mb-1.5 block text-sm font-medium">
                        비밀번호
                    </label>
                    <input
                        id="password"
                        type="password"
                        autoComplete="current-password"
                        required
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                        className={authInputCls}
                    />
                </div>
                {error && (
                    <p
                        role="alert"
                        className="rounded-xl bg-rose-50 px-3.5 py-2.5 text-sm text-rose-700 dark:bg-rose-500/10 dark:text-rose-400"
                    >
                        {error}
                    </p>
                )}
                <button
                    type="submit"
                    disabled={busy}
                    className="inline-flex w-full items-center justify-center gap-2 rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-60"
                >
                    {busy && <Spinner className="size-4" />}
                    로그인
                </button>
            </form>
            <GoogleButton text="signin_with" onCredential={google} />
            <p className="mt-6 text-center text-sm text-zinc-500">
                아직 계정이 없나요?{' '}
                <Link href="/signup" className="font-semibold text-indigo-600 hover:underline dark:text-indigo-400">
                    회원가입
                </Link>
            </p>
        </AuthShell>
    );
}
