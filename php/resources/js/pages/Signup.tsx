import { Link } from '@inertiajs/react';
import { type FormEvent } from 'react';
import { useAuthForm } from '../lib/useAuthForm';
import { AuthShell, authInputCls } from '../components/AuthShell';
import { GoogleButton } from '../components/GoogleButton';
import { Spinner } from '../components/Spinner';

const MIN_PASSWORD = 8;

export default function Signup() {
    const { email, setEmail, password, setPassword, name, setName, error, setError, busy, submit, google } =
        useAuthForm('/signup');

    const handleSubmit = (e: FormEvent) => {
        e.preventDefault();
        if (password.length < MIN_PASSWORD) {
            setError(`비밀번호는 ${MIN_PASSWORD}자 이상이어야 해요.`);
            return;
        }
        submit();
    };

    return (
        <AuthShell title="회원가입" subtitle="좋아하는 웹페이지를 한곳에 모아보세요.">
            <form onSubmit={handleSubmit} className="space-y-4">
                <div>
                    <label htmlFor="name" className="mb-1.5 block text-sm font-medium">
                        이름 <span className="font-normal text-zinc-400">(선택)</span>
                    </label>
                    <input
                        id="name"
                        type="text"
                        autoComplete="name"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        className={authInputCls}
                    />
                </div>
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
                        autoComplete="new-password"
                        required
                        minLength={MIN_PASSWORD}
                        value={password}
                        onChange={(e) => setPassword(e.target.value)}
                        className={authInputCls}
                        aria-describedby="password-hint"
                    />
                    <p id="password-hint" className="mt-1.5 text-xs text-zinc-500">
                        {MIN_PASSWORD}자 이상 입력해 주세요.
                    </p>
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
                    가입하기
                </button>
            </form>
            <GoogleButton text="signup_with" onCredential={google} />
            <p className="mt-6 text-center text-sm text-zinc-500">
                이미 계정이 있나요?{' '}
                <Link href="/login" className="font-semibold text-indigo-600 hover:underline dark:text-indigo-400">
                    로그인
                </Link>
            </p>
        </AuthShell>
    );
}
