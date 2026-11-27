import { useCallback, useEffect, useMemo, useRef, useState, type DragEvent, type KeyboardEvent } from 'react';
import { api, type ComposePayload } from '@/lib/api';
import { isValidEmail } from '@/lib/compose';
import { formatBytes } from '@/lib/dates';
import { queueSend } from '@/lib/sendQueue';
import { errorMessage, useMail } from '@/store/mail';
import { useUi, type ComposeWindowModel } from '@/store/ui';
import { RecipientInput } from './RecipientInput';
import { RichEditor } from './RichEditor';
import { Icon, IconButton, focusRing } from './ui';

const AUTOSAVE_DELAY = 2000;
const MAX_TOTAL_BYTES = 25 * 1024 * 1024;

const TITLES = { new: 'Mensaje nuevo', reply: 'Respuesta', reply_all: 'Respuesta', forward: 'Reenviar' } as const;

const hasText = (html: string) => html.replace(/<[^>]*>/g, '').replace(/&nbsp;/g, ' ').trim().length > 0;

export function ComposeWindow({ model }: { model: ComposeWindowModel }) {
    const { key, init, state } = model;
    const accounts = useMail((s) => s.accounts);
    const setState = useUi((s) => s.setComposeState);
    const closeCompose = useUi((s) => s.closeCompose);
    const toast = useUi((s) => s.toast);

    const [accountId, setAccountId] = useState<number | null>(init.accountId ?? accounts[0]?.id ?? null);
    const [to, setTo] = useState<string[]>(init.to ?? []);
    const [cc, setCc] = useState<string[]>(init.cc ?? []);
    const [bcc, setBcc] = useState<string[]>(init.bcc ?? []);
    const [showCc, setShowCc] = useState((init.cc?.length ?? 0) > 0);
    const [showBcc, setShowBcc] = useState((init.bcc?.length ?? 0) > 0);
    const [subject, setSubject] = useState(init.subject ?? '');
    const [html, setHtml] = useState(init.html ?? '');
    const [files, setFiles] = useState<File[]>(init.attachments ?? []);
    const [dragging, setDragging] = useState(false);
    const [status, setStatus] = useState<'' | 'saving' | 'saved' | 'error'>('');

    const draftId = useRef<number | undefined>(init.draftId);
    const saving = useRef<Promise<void> | null>(null);
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const dirty = useRef(false);
    const done = useRef(false);
    const fileInput = useRef<HTMLInputElement>(null);

    // Always read the freshest values from callbacks that outlive a render.
    const latest = useRef({ accountId, to, cc, bcc, subject, html, files });
    latest.current = { accountId, to, cc, bcc, subject, html, files };

    // The account may only be known after the accounts load.
    useEffect(() => {
        if (accountId === null && accounts[0]) setAccountId(accounts[0].id);
    }, [accounts, accountId]);

    const hasContent = () => {
        const v = latest.current;
        return v.to.length > 0 || v.cc.length > 0 || v.bcc.length > 0 || v.subject.trim() !== '' || hasText(v.html) || v.files.length > 0;
    };

    const payload = useCallback((): ComposePayload | null => {
        const v = latest.current;
        if (v.accountId === null) return null;
        return {
            account_id: v.accountId,
            mode: init.mode,
            source_message_id: init.sourceMessageId,
            draft_id: draftId.current,
            to: v.to,
            cc: v.cc,
            bcc: v.bcc,
            subject: v.subject,
            html: v.html,
        };
    }, [init.mode, init.sourceMessageId]);

    const saveDraft = useCallback((): Promise<void> => {
        if (saving.current) return saving.current;
        const body = payload();
        if (!body || !hasContent()) return Promise.resolve();
        dirty.current = false;
        setStatus('saving');
        const run = api
            .saveDraft(body, latest.current.files)
            .then(({ id }) => {
                draftId.current = id ?? undefined;
                setStatus('saved');
            })
            .catch(() => {
                dirty.current = true;
                setStatus('error');
            })
            .finally(() => {
                saving.current = null;
            });
        saving.current = run;
        return run;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [payload]);

    // Debounced autosave whenever the content changes.
    const touch = useCallback(() => {
        dirty.current = true;
        if (timer.current) clearTimeout(timer.current);
        timer.current = setTimeout(() => {
            if (!done.current && dirty.current) void saveDraft();
        }, AUTOSAVE_DELAY);
    }, [saveDraft]);

    useEffect(() => () => void (timer.current && clearTimeout(timer.current)), []);

    const totalBytes = useMemo(() => files.reduce((n, f) => n + f.size, 0), [files]);

    const addFiles = (incoming: File[]) => {
        if (incoming.length === 0) return;
        if (totalBytes + incoming.reduce((n, f) => n + f.size, 0) > MAX_TOTAL_BYTES) {
            toast('Los adjuntos no pueden superar los 25 MB en total.', { kind: 'error' });
            return;
        }
        setFiles((current) => [...current, ...incoming]);
        touch();
    };

    const close = async () => {
        done.current = true;
        if (timer.current) clearTimeout(timer.current);
        if (hasContent()) {
            await saving.current;
            if (dirty.current || draftId.current === undefined) await saveDraft();
            if (draftId.current !== undefined) toast('Borrador guardado');
        } else if (draftId.current !== undefined) {
            void api.deleteDraft(draftId.current).catch(() => undefined);
        }
        closeCompose(key);
    };

    const discard = async () => {
        done.current = true;
        if (timer.current) clearTimeout(timer.current);
        await saving.current;
        if (draftId.current !== undefined) {
            try {
                await api.deleteDraft(draftId.current);
            } catch (e) {
                toast(`No se pudo eliminar el borrador: ${errorMessage(e)}`, { kind: 'error' });
            }
        }
        closeCompose(key);
        toast('Borrador descartado');
    };

    const send = async () => {
        const v = latest.current;
        const all = [...v.to, ...v.cc, ...v.bcc];
        if (all.length === 0) {
            toast('Añade al menos un destinatario.', { kind: 'error' });
            return;
        }
        const invalid = all.find((a) => !isValidEmail(a));
        if (invalid) {
            toast(`"${invalid}" no es una dirección de correo válida.`, { kind: 'error' });
            return;
        }
        if (v.subject.trim() === '' && !window.confirm('¿Enviar este mensaje sin asunto?')) return;
        done.current = true;
        if (timer.current) clearTimeout(timer.current);
        await saving.current; // so draft_id is known and the server can drop the draft
        const body = payload();
        if (!body) return;
        queueSend(body, v.files);
        closeCompose(key);
    };

    const onKeyDown = (e: KeyboardEvent) => {
        if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
            e.preventDefault();
            void send();
        } else if (e.key === 'Escape' && state === 'maximized') {
            setState(key, 'normal');
        }
    };

    const onDrop = (e: DragEvent) => {
        e.preventDefault();
        setDragging(false);
        addFiles(Array.from(e.dataTransfer.files));
    };

    const title = subject.trim() || TITLES[init.mode];
    const minimized = state === 'minimized';
    const maximized = state === 'maximized';
    const account = accounts.find((a) => a.id === accountId);

    const geometry = maximized
        ? 'fixed inset-0 z-50 sm:inset-auto sm:top-1/2 sm:left-1/2 sm:h-[min(88vh,820px)] sm:w-[min(920px,94vw)] sm:-translate-x-1/2 sm:-translate-y-1/2 sm:rounded-2xl'
        : minimized
          ? 'relative h-10 w-64 rounded-t-lg max-sm:fixed max-sm:right-2 max-sm:bottom-0 max-sm:z-40'
          : 'max-sm:fixed max-sm:inset-0 max-sm:z-50 sm:relative sm:h-[min(520px,calc(100vh-1rem))] sm:w-[540px] sm:rounded-t-lg';

    return (
        <>
            {maximized && <div className="fixed inset-0 z-40 bg-black/40" onClick={() => setState(key, 'normal')} aria-hidden="true" />}
            <section
                role="dialog"
                aria-label={`${TITLES[init.mode]}: ${title}`}
                onKeyDown={onKeyDown}
                onDragOver={(e) => {
                    e.preventDefault();
                    setDragging(true);
                }}
                onDragLeave={() => setDragging(false)}
                onDrop={onDrop}
                className={`flex flex-col overflow-hidden bg-white shadow-window ${geometry}`}
            >
                <header
                    className="flex h-10 shrink-0 cursor-pointer items-center bg-[#f2f6fc] pr-1 pl-4 text-sm font-medium text-[#1f1f1f]"
                    onClick={() => setState(key, minimized ? 'normal' : 'minimized')}
                >
                    <span className="flex-1 truncate">{title}</span>
                    <span className="flex" onClick={(e) => e.stopPropagation()}>
                        <IconButton icon={minimized ? 'expand_less' : 'minimize'} label={minimized ? 'Restaurar' : 'Minimizar'} iconSize={18} className="h-8 w-8" onClick={() => setState(key, minimized ? 'normal' : 'minimized')} />
                        <span className="hidden sm:flex"><IconButton icon={maximized ? 'close_fullscreen' : 'open_in_full'} label={maximized ? 'Salir de pantalla completa' : 'Pantalla completa'} iconSize={18} className="h-8 w-8" onClick={() => setState(key, maximized ? 'normal' : 'maximized')} /></span>
                        <IconButton icon="close" label="Guardar y cerrar" iconSize={18} className="h-8 w-8" onClick={() => void close()} />
                    </span>
                </header>

                {!minimized && (
                    <div className="relative flex min-h-0 flex-1 flex-col">
                        {accounts.length > 1 && (
                            <div className="flex min-h-10 items-center gap-2 border-b border-line px-4 text-sm">
                                <label htmlFor={`from-${key}`} className="w-8 shrink-0 text-[#5f6368]">De</label>
                                <select
                                    id={`from-${key}`}
                                    value={accountId ?? ''}
                                    onChange={(e) => {
                                        setAccountId(Number(e.target.value));
                                        touch();
                                    }}
                                    className="h-8 min-w-0 flex-1 bg-transparent outline-none"
                                >
                                    {accounts.map((a) => (
                                        <option key={a.id} value={a.id}>{`${a.name} <${a.email}>`}</option>
                                    ))}
                                </select>
                            </div>
                        )}
                        <RecipientInput
                            label="Para"
                            values={to}
                            onChange={(v) => {
                                setTo(v);
                                touch();
                            }}
                            autoFocus={init.mode === 'new' && !init.draftId}
                            trailing={
                                <span className="flex gap-2 pt-1.5 text-sm text-[#5f6368]">
                                    {!showCc && <button type="button" onClick={() => setShowCc(true)} className="hover:underline">Cc</button>}
                                    {!showBcc && <button type="button" onClick={() => setShowBcc(true)} className="hover:underline">Cco</button>}
                                </span>
                            }
                        />
                        {showCc && <RecipientInput label="Cc" values={cc} onChange={(v) => { setCc(v); touch(); }} />}
                        {showBcc && <RecipientInput label="Cco" values={bcc} onChange={(v) => { setBcc(v); touch(); }} />}
                        <div className="border-b border-line px-4">
                            <input
                                aria-label="Asunto"
                                placeholder="Asunto"
                                value={subject}
                                onChange={(e) => {
                                    setSubject(e.target.value);
                                    touch();
                                }}
                                className="h-10 w-full bg-transparent text-sm outline-none placeholder:text-[#5f6368]"
                            />
                        </div>

                        <RichEditor
                            className="flex-1"
                            initialHtml={html}
                            autoFocus={init.mode !== 'new' || (init.to?.length ?? 0) > 0}
                            onChange={(h) => {
                                setHtml(h);
                                touch();
                            }}
                            onFiles={addFiles}
                        />

                        {files.length > 0 && (
                            <ul aria-label="Adjuntos" className="flex max-h-24 shrink-0 flex-wrap gap-2 overflow-y-auto px-4 pb-2">
                                {files.map((f, i) => (
                                    <li key={`${f.name}-${i}`} className="flex max-w-full items-center gap-1.5 rounded-lg border border-[#c4c7c5] py-1 pr-1 pl-2 text-xs">
                                        <Icon name="attach_file" size={16} />
                                        <span className="truncate">{f.name}</span>
                                        <span className="text-[#5f6368]">({formatBytes(f.size)})</span>
                                        <button type="button" aria-label={`Quitar ${f.name}`} onClick={() => { setFiles(files.filter((_, j) => j !== i)); touch(); }} className="flex rounded-full hover:bg-black/10">
                                            <Icon name="close" size={16} />
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}

                        <footer className="flex shrink-0 items-center gap-1 px-4 pt-1 pb-3">
                            <div className="flex overflow-hidden rounded-full bg-accent text-white">
                                <button type="button" onClick={() => void send()} aria-keyshortcuts="Control+Enter" title="Enviar (Ctrl+Enter)" className={`h-9 pr-4 pl-5 text-sm font-medium hover:bg-[#0a4cb8] ${focusRing}`}>
                                    Enviar
                                </button>
                                <span className="my-2 w-px bg-white/40" aria-hidden="true" />
                                <button type="button" disabled title="Más opciones de envío (próximamente)" aria-label="Más opciones de envío" className="flex h-9 w-8 items-center justify-center opacity-90">
                                    <Icon name="arrow_drop_down" size={20} />
                                </button>
                            </div>
                            <input ref={fileInput} type="file" multiple hidden aria-label="Adjuntar archivos" onChange={(e) => { addFiles(Array.from(e.target.files ?? [])); e.target.value = ''; }} />
                            <IconButton icon="attach_file" label="Adjuntar archivos" className="ml-2" onClick={() => fileInput.current?.click()} />
                            <span className="ml-2 flex-1 truncate text-xs text-[#5f6368]" aria-live="polite">
                                {status === 'saving' ? 'Guardando…' : status === 'saved' ? 'Borrador guardado' : status === 'error' ? 'No se pudo guardar el borrador' : account ? `Desde ${account.email}` : ''}
                            </span>
                            <IconButton icon="delete" label="Descartar borrador" onClick={() => void discard()} />
                        </footer>

                        {dragging && (
                            <div className="pointer-events-none absolute inset-0 z-10 flex items-center justify-center bg-accent-soft/80 text-lg font-medium text-accent">
                                Suelta los archivos para adjuntarlos
                            </div>
                        )}
                    </div>
                )}
            </section>
        </>
    );
}

export function ComposeDock() {
    const windows = useUi((s) => s.compose);
    if (windows.length === 0) return null;
    return (
        <div className="pointer-events-none fixed right-4 bottom-0 z-40 flex flex-row-reverse items-end gap-3 [&>*]:pointer-events-auto max-sm:right-0">
            {[...windows].reverse().map((w) => (
                <ComposeWindow key={w.key} model={w} />
            ))}
        </div>
    );
}
