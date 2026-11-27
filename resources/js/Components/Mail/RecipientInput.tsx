import { useEffect, useId, useRef, useState, type ClipboardEvent, type KeyboardEvent } from 'react';
import { api } from '@/lib/api';
import { isValidEmail } from '@/lib/compose';
import type { MailAddress } from '@/types/mail';
import { Avatar, Icon } from './ui';

interface Props {
    label: string;
    values: string[];
    onChange: (values: string[]) => void;
    autoFocus?: boolean;
    trailing?: React.ReactNode;
}

const SEPARATORS = /[,;\s]+/;

/** Recipient field: chips + contact autocomplete (GET /contacts?q=). */
export function RecipientInput({ label, values, onChange, autoFocus, trailing }: Props) {
    const [text, setText] = useState('');
    const [suggestions, setSuggestions] = useState<MailAddress[]>([]);
    const [active, setActive] = useState(0);
    const inputRef = useRef<HTMLInputElement>(null);
    const listId = useId();
    const request = useRef(0);

    useEffect(() => {
        const q = text.trim();
        if (q.length < 1) {
            setSuggestions([]);
            return;
        }
        const id = ++request.current;
        const timer = setTimeout(async () => {
            try {
                const found = await api.contacts(q);
                if (id === request.current) {
                    setSuggestions(found.filter((c) => !values.includes(c.email)));
                    setActive(0);
                }
            } catch {
                if (id === request.current) setSuggestions([]);
            }
        }, 150);
        return () => clearTimeout(timer);
    }, [text, values]);

    const add = (raw: string[]) => {
        const next = [...values];
        for (const item of raw.map((r) => r.trim()).filter(Boolean)) {
            if (!next.includes(item)) next.push(item);
        }
        if (next.length !== values.length) onChange(next);
    };

    const commit = () => {
        if (text.trim()) add(text.split(SEPARATORS));
        setText('');
        setSuggestions([]);
    };

    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (suggestions.length > 0) {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                setActive((a) => (a + 1) % suggestions.length);
                return;
            }
            if (e.key === 'ArrowUp') {
                e.preventDefault();
                setActive((a) => (a - 1 + suggestions.length) % suggestions.length);
                return;
            }
            if (e.key === 'Enter' || e.key === 'Tab') {
                e.preventDefault();
                add([suggestions[active].email]);
                setText('');
                setSuggestions([]);
                return;
            }
        }
        if (['Enter', ',', ';', ' ', 'Tab'].includes(e.key) && text.trim()) {
            e.preventDefault();
            commit();
        } else if (e.key === 'Backspace' && !text && values.length > 0) {
            onChange(values.slice(0, -1));
        } else if (e.key === 'Escape' && suggestions.length > 0) {
            e.stopPropagation();
            setSuggestions([]);
        }
    };

    const onPaste = (e: ClipboardEvent<HTMLInputElement>) => {
        const pasted = e.clipboardData.getData('text');
        if (SEPARATORS.test(pasted.trim())) {
            e.preventDefault();
            add(pasted.split(SEPARATORS));
        }
    };

    return (
        <div className="relative flex min-h-10 items-start gap-2 border-b border-line px-4 py-1" onClick={() => inputRef.current?.focus()}>
            <span className="w-8 shrink-0 pt-1.5 text-sm text-[#5f6368]">{label}</span>
            <div className="flex min-w-0 flex-1 flex-wrap items-center gap-1">
                {values.map((value) => (
                    <span key={value} className={`inline-flex max-w-full items-center gap-1 rounded-full border py-0.5 pr-1 pl-2.5 text-sm ${isValidEmail(value) ? 'border-[#c4c7c5]' : 'border-[#b3261e] text-[#b3261e]'}`}>
                        <span className="truncate">{value}</span>
                        <button type="button" aria-label={`Quitar ${value}`} onClick={() => onChange(values.filter((v) => v !== value))} className="flex rounded-full hover:bg-black/10">
                            <Icon name="close" size={16} />
                        </button>
                    </span>
                ))}
                <input
                    ref={inputRef}
                    autoFocus={autoFocus}
                    role="combobox"
                    aria-label={label === 'Para' ? 'Destinatarios' : label === 'Cc' ? 'Con copia' : 'Con copia oculta'}
                    aria-expanded={suggestions.length > 0}
                    aria-controls={listId}
                    aria-autocomplete="list"
                    value={text}
                    onChange={(e) => setText(e.target.value)}
                    onKeyDown={onKeyDown}
                    onPaste={onPaste}
                    onBlur={() => setTimeout(commit, 120)}
                    className="h-8 min-w-24 flex-1 bg-transparent text-sm outline-none"
                />
            </div>
            {trailing}
            {suggestions.length > 0 && (
                <ul id={listId} role="listbox" className="absolute top-full left-12 z-20 max-h-60 w-80 max-w-[calc(100%-3rem)] overflow-y-auto rounded-lg bg-white py-1 shadow-[0_2px_6px_2px_rgba(60,64,67,.15),0_1px_2px_0_rgba(60,64,67,.3)]">
                    {suggestions.map((s, i) => (
                        <li
                            key={s.email}
                            role="option"
                            aria-selected={i === active}
                            onMouseDown={(e) => {
                                e.preventDefault();
                                add([s.email]);
                                setText('');
                                setSuggestions([]);
                            }}
                            className={`flex cursor-pointer items-center gap-3 px-4 py-1.5 text-sm ${i === active ? 'bg-row-hover' : ''}`}
                        >
                            <Avatar name={s.name || s.email} size={28} />
                            <span className="min-w-0">
                                <span className="block truncate">{s.name || s.email}</span>
                                {s.name && <span className="block truncate text-xs text-[#5f6368]">{s.email}</span>}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
