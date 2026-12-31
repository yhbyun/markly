import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Copy, Trash2 } from 'lucide-react';
import { api, ApiError, type AccessToken, type CreatedAccessToken } from '../api';
import { Modal } from './Modal';
import { Spinner } from './Spinner';
import { useToast } from './Toast';

interface McpTokensDialogProps {
    open: boolean;
    onClose: () => void;
}

const dateFormat = new Intl.DateTimeFormat('ko-KR', { dateStyle: 'medium', timeStyle: 'short' });

function formatDate(iso: string | null): string {
    return iso ? dateFormat.format(new Date(iso)) : '사용 전';
}

/** The command that registers Markly's MCP server in Claude Code with this token. */
function claudeCommand(token: string): string {
    return `claude mcp add --transport http markly ${window.location.origin}/mcp --header "Authorization: Bearer ${token}"`;
}

/** Personal access tokens that let an MCP client (Claude Code, an IDE) read the user's bookmarks. */
export function McpTokensDialog({ open, onClose }: McpTokensDialogProps) {
    const toast = useToast();
    const [tokens, setTokens] = useState<AccessToken[] | null>(null);
    const [name, setName] = useState('Claude Code');
    const [busy, setBusy] = useState(false);
    const [created, setCreated] = useState<CreatedAccessToken | null>(null);

    const load = useCallback(() => {
        api.tokens()
            .then(setTokens)
            .catch((err) => toast.show(err instanceof ApiError ? err.message : '토큰 목록을 불러오지 못했어요.', 'error'));
    }, [toast]);

    useEffect(() => {
        if (!open) {
            // The plain token is shown once: closing the dialog forgets it.
            setCreated(null);
            return;
        }
        load();
    }, [open, load]);

    async function create(e: FormEvent) {
        e.preventDefault();
        if (!name.trim() || busy) return;
        setBusy(true);
        try {
            const token = await api.createToken(name.trim());
            setCreated(token);
            load();
        } catch (err) {
            toast.show(err instanceof ApiError ? err.message : '토큰을 만들지 못했어요.', 'error');
        } finally {
            setBusy(false);
        }
    }

    async function remove(token: AccessToken) {
        try {
            await api.deleteToken(token.id);
            if (created?.id === token.id) setCreated(null);
            setTokens((list) => list?.filter((t) => t.id !== token.id) ?? null);
            toast.show(`'${token.name}' 토큰을 삭제했어요. 이 토큰을 쓰던 클라이언트는 더 이상 연결되지 않아요.`);
        } catch (err) {
            toast.show(err instanceof ApiError ? err.message : '토큰을 삭제하지 못했어요.', 'error');
        }
    }

    async function copy(text: string) {
        try {
            await navigator.clipboard.writeText(text);
            toast.show('복사했어요.');
        } catch {
            toast.show('복사하지 못했어요. 직접 선택해서 복사해주세요.', 'error');
        }
    }

    return (
        <Modal open={open} onClose={onClose} title="MCP 연결" busy={busy}>
            <div className="space-y-5 text-sm">
                <p className="text-zinc-600 dark:text-zinc-400">
                    Claude Code 같은 MCP 클라이언트가 내 북마크를 검색하고 읽을 수 있게 토큰을 만듭니다. 이 토큰으로는
                    북마크를 바꾸거나 지울 수 없습니다.
                </p>

                <form onSubmit={create} className="flex gap-2">
                    <label className="sr-only" htmlFor="mcp-token-name">
                        토큰 이름
                    </label>
                    <input
                        id="mcp-token-name"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        maxLength={50}
                        placeholder="예: 회사 노트북의 Claude Code"
                        className="min-w-0 flex-1 rounded-lg border border-zinc-300 bg-white px-3 py-2 dark:border-zinc-700 dark:bg-zinc-900"
                    />
                    <button
                        type="submit"
                        disabled={busy || !name.trim()}
                        className="flex items-center gap-2 rounded-lg bg-indigo-600 px-4 py-2 font-medium text-white disabled:opacity-50"
                    >
                        {busy && <Spinner className="size-4" />}
                        토큰 만들기
                    </button>
                </form>

                {created && (
                    <div className="space-y-2 rounded-lg bg-amber-50 p-3 ring-1 ring-amber-200 dark:bg-amber-500/10 dark:ring-amber-500/30">
                        <p className="font-medium text-amber-900 dark:text-amber-200">
                            토큰은 지금 한 번만 보입니다. 아래 명령을 터미널에서 실행하면 Claude Code에 Markly가 연결됩니다.
                        </p>
                        <pre className="overflow-x-auto rounded bg-white p-2 text-xs whitespace-pre-wrap break-all dark:bg-zinc-900">
                            {claudeCommand(created.plainTextToken)}
                        </pre>
                        <button
                            type="button"
                            onClick={() => copy(claudeCommand(created.plainTextToken))}
                            className="flex items-center gap-1 text-xs font-medium text-indigo-700 dark:text-indigo-300"
                        >
                            <Copy className="size-3.5" aria-hidden="true" />
                            명령 복사
                        </button>
                    </div>
                )}

                <div>
                    <h3 className="mb-2 font-medium">만든 토큰</h3>
                    {tokens === null ? (
                        <Spinner className="size-4" />
                    ) : tokens.length === 0 ? (
                        <p className="text-zinc-500">아직 만든 토큰이 없습니다.</p>
                    ) : (
                        <ul className="divide-y divide-zinc-100 dark:divide-zinc-800">
                            {tokens.map((token) => (
                                <li key={token.id} className="flex items-center justify-between gap-3 py-2">
                                    <div className="min-w-0">
                                        <p className="truncate font-medium">{token.name}</p>
                                        <p className="text-xs text-zinc-500">
                                            만든 날 {formatDate(token.createdAt)} · 마지막 사용 {formatDate(token.lastUsedAt)}
                                        </p>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => remove(token)}
                                        aria-label={`${token.name} 토큰 삭제`}
                                        className="rounded p-2 text-zinc-500 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-500/10"
                                    >
                                        <Trash2 className="size-4" aria-hidden="true" />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </div>
        </Modal>
    );
}
