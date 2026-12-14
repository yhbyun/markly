import { useId, useState, type KeyboardEvent } from 'react';
import { X } from 'lucide-react';
import { MAX_TAGS, normalizeTag } from '../lib/tags';

interface TagInputProps {
    value: string[];
    onChange: (tags: string[]) => void;
    suggestions?: string[];
    max?: number;
    id?: string;
}

export function TagInput({ value, onChange, suggestions = [], max = MAX_TAGS, id }: TagInputProps) {
    const [text, setText] = useState('');
    const generatedId = useId();
    const inputId = id ?? generatedId;
    const full = value.length >= max;

    const addTags = (raws: string[]): string[] => {
        const next = [...value];
        for (const raw of raws) {
            const tag = normalizeTag(raw);
            if (tag && !next.includes(tag) && next.length < max) next.push(tag);
        }
        if (next.length !== value.length) onChange(next);
        return next;
    };

    const removeTag = (tag: string) => onChange(value.filter((t) => t !== tag));

    const handleChange = (raw: string) => {
        if (full) return;
        if (raw.includes(',')) {
            const parts = raw.split(',');
            const rest = parts.pop() ?? '';
            addTags(parts);
            setText(rest);
        } else {
            setText(raw);
        }
    };

    const handleKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        // Ignore Enter while an IME (e.g. Korean) composition is in progress.
        if (e.nativeEvent.isComposing) return;
        if (e.key === 'Enter') {
            e.preventDefault();
            if (text.trim()) {
                addTags([text]);
                setText('');
            }
        } else if (e.key === 'Backspace' && text === '' && value.length > 0) {
            e.preventDefault();
            onChange(value.slice(0, -1));
        }
    };

    const query = normalizeTag(text);
    const matches = query ? suggestions.filter((s) => s.startsWith(query) && !value.includes(s)).slice(0, 6) : [];

    return (
        <div>
            <div className="flex min-h-11 flex-wrap items-center gap-1.5 rounded-xl border border-zinc-200 bg-white px-2.5 py-2 focus-within:border-indigo-500 focus-within:ring-2 focus-within:ring-indigo-500/20 dark:border-zinc-700 dark:bg-zinc-950">
                {value.map((tag) => (
                    <span
                        key={tag}
                        className="inline-flex items-center gap-1 rounded-lg bg-indigo-50 py-1 pr-1 pl-2 text-xs font-medium text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300"
                    >
                        #{tag}
                        <button
                            type="button"
                            onClick={() => removeTag(tag)}
                            className="rounded p-0.5 hover:bg-indigo-100 dark:hover:bg-indigo-500/25"
                            aria-label={`${tag} 태그 삭제`}
                        >
                            <X className="size-3" aria-hidden="true" />
                        </button>
                    </span>
                ))}
                <input
                    id={inputId}
                    type="text"
                    value={text}
                    onChange={(e) => handleChange(e.target.value)}
                    onKeyDown={handleKeyDown}
                    onBlur={() => {
                        if (text.trim()) {
                            addTags([text]);
                            setText('');
                        }
                    }}
                    // Not `disabled`: that would drop focus mid-typing when the last tag is added.
                    readOnly={full}
                    aria-disabled={full || undefined}
                    placeholder={full ? `태그는 최대 ${max}개까지` : value.length ? '' : '태그 입력 후 Enter 또는 쉼표'}
                    enterKeyHint="enter"
                    autoCapitalize="none"
                    autoComplete="off"
                    className="min-w-24 flex-1 bg-transparent py-1 text-sm outline-none placeholder:text-zinc-400 read-only:cursor-not-allowed"
                    aria-describedby={`${inputId}-hint`}
                />
            </div>
            {matches.length > 0 && (
                <div className="mt-2 flex flex-wrap gap-1.5" aria-label="추천 태그">
                    {matches.map((s) => (
                        <button
                            key={s}
                            type="button"
                            // Prevent input blur from committing the partial text before the click.
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => {
                                addTags([s]);
                                setText('');
                            }}
                            className="rounded-lg bg-zinc-100 px-2 py-1 text-xs text-zinc-600 hover:bg-zinc-200 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:bg-zinc-700"
                        >
                            #{s}
                        </button>
                    ))}
                </div>
            )}
            <p id={`${inputId}-hint`} className="mt-1.5 text-xs text-zinc-500">
                {value.length}/{max}
            </p>
        </div>
    );
}
