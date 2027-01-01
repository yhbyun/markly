import { useState, type FormEvent } from 'react';
import { api, ApiError } from '../api';
import { Modal } from './Modal';
import { Spinner } from './Spinner';
import { useToast } from './Toast';

interface SlackDialogProps {
    open: boolean;
    onClose: () => void;
    /** Whether the user already saved a webhook when the page loaded. */
    connected: boolean;
}

/** Paste a Slack incoming webhook so the weekly digest also goes to a Slack channel. */
export function SlackDialog({ open, onClose, connected: initiallyConnected }: SlackDialogProps) {
    const toast = useToast();
    const [connected, setConnected] = useState(initiallyConnected);
    const [url, setUrl] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    async function run(action: () => Promise<void>, fallback: string) {
        setBusy(true);
        setError(null);
        try {
            await action();
        } catch (err) {
            setError(err instanceof ApiError ? err.message : fallback);
        } finally {
            setBusy(false);
        }
    }

    function save(e: FormEvent) {
        e.preventDefault();
        if (!url.trim() || busy) return;
        void run(async () => {
            setConnected((await api.connectSlack(url.trim())).slackConnected);
            setUrl('');
            toast.show('Slack을 연결했어요. 테스트 메시지로 확인해보세요.');
        }, 'webhook URL을 저장하지 못했어요.');
    }

    function test() {
        void run(async () => {
            await api.testSlack();
            toast.show('테스트 메시지를 보냈어요. Slack 채널을 확인해보세요.');
        }, '테스트 메시지를 보내지 못했어요.');
    }

    function disconnect() {
        void run(async () => {
            setConnected((await api.disconnectSlack()).slackConnected);
            toast.show('Slack 연결을 끊었어요.');
        }, '연결을 끊지 못했어요.');
    }

    return (
        <Modal open={open} onClose={onClose} title="Slack 연결" busy={busy}>
            <div className="space-y-5 text-sm">
                <p className="text-zinc-600 dark:text-zinc-400">
                    Slack 채널에 incoming webhook을 만들고 URL을 붙여넣으면, 월요일 주간 메일과 같은 내용이 그 채널에도
                    올라옵니다. 주간 메일을 끄면 Slack으로도 가지 않아요.
                </p>

                {connected ? (
                    <div className="space-y-3 rounded-lg bg-emerald-50 p-3 ring-1 ring-emerald-200 dark:bg-emerald-500/10 dark:ring-emerald-500/30">
                        <p className="font-medium text-emerald-900 dark:text-emerald-200">Slack 채널이 연결되어 있어요.</p>
                        <div className="flex gap-2">
                            <button
                                type="button"
                                onClick={test}
                                disabled={busy}
                                className="flex items-center gap-2 rounded-lg bg-indigo-600 px-3 py-1.5 font-medium text-white disabled:opacity-50"
                            >
                                {busy && <Spinner className="size-4" />}
                                테스트 메시지 보내기
                            </button>
                            <button
                                type="button"
                                onClick={disconnect}
                                disabled={busy}
                                className="rounded-lg px-3 py-1.5 font-medium text-red-600 ring-1 ring-zinc-300 hover:bg-red-50 disabled:opacity-50 dark:ring-zinc-700 dark:hover:bg-red-500/10"
                            >
                                연결 끊기
                            </button>
                        </div>
                    </div>
                ) : null}

                <form onSubmit={save} className="space-y-2">
                    <label className="block font-medium" htmlFor="slack-webhook-url">
                        {connected ? '다른 채널로 바꾸기' : 'Webhook URL'}
                    </label>
                    <div className="flex gap-2">
                        <input
                            id="slack-webhook-url"
                            type="url"
                            value={url}
                            onChange={(e) => setUrl(e.target.value)}
                            placeholder="https://hooks.slack.com/services/..."
                            autoComplete="off"
                            className="min-w-0 flex-1 rounded-lg border border-zinc-300 bg-white px-3 py-2 dark:border-zinc-700 dark:bg-zinc-900"
                        />
                        <button
                            type="submit"
                            disabled={busy || !url.trim()}
                            className="rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white disabled:opacity-50"
                        >
                            저장
                        </button>
                    </div>
                </form>

                {error && (
                    <p role="alert" className="text-red-600 dark:text-red-400">
                        {error}
                    </p>
                )}
            </div>
        </Modal>
    );
}
