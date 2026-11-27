import { useEffect, useMemo, useState } from 'react';
import { buildReply, displayName, formatAddress } from '@/lib/compose';
import { formatBytes, formatFullDate, formatListDate } from '@/lib/dates';
import { closeConversation } from '@/lib/nav';
import { queueSend } from '@/lib/sendQueue';
import { actOnConversations, labelColor } from '@/lib/actions';
import { successText, useMail } from '@/store/mail';
import { useUi, type ComposeInit } from '@/store/ui';
import type { AttachmentMeta, ComposeMode, MailAddress, MessageAction, MessageDetail } from '@/types/mail';
import { MessageFrame } from './MessageFrame';
import { RecipientInput } from './RecipientInput';
import { RichEditor } from './RichEditor';
import { Avatar, Icon, IconButton, LabelChip, Menu, MenuItem, colorFor, focusRing } from './ui';

type ReplyMode = Exclude<ComposeMode, 'new'>;

function attachmentIcon(type: string): string {
    if (type.startsWith('image/')) return 'image';
    if (type === 'application/pdf') return 'picture_as_pdf';
    if (type.includes('word') || type.includes('document')) return 'description';
    if (type.includes('sheet') || type.includes('excel')) return 'table_chart';
    if (type.includes('zip') || type.includes('compressed')) return 'folder_zip';
    return 'draft';
}

function AttachmentCard({ attachment }: { attachment: AttachmentMeta }) {
    return (
        <a
            href={attachment.url}
            download={attachment.filename}
            title={`Descargar ${attachment.filename}`}
            className={`flex w-60 max-w-full items-center gap-3 rounded-lg border border-[#c4c7c5] bg-white py-2 pr-3 pl-3 text-sm hover:bg-row-hover ${focusRing}`}
        >
            <Icon name={attachmentIcon(attachment.content_type)} size={28} className="text-[#d93025]" />
            <span className="min-w-0 flex-1">
                <span className="block truncate font-medium">{attachment.filename}</span>
                <span className="block text-xs text-[#5f6368]">{formatBytes(attachment.size)}</span>
            </span>
            <Icon name="download" size={20} className="text-[#444746]" />
        </a>
    );
}

function AddressLine({ label, list }: { label: string; list: MailAddress[] }) {
    if (list.length === 0) return null;
    return (
        <div className="flex gap-2">
            <span className="w-8 shrink-0 text-right text-[#5f6368]">{label}</span>
            <span className="min-w-0 break-words">{list.map(formatAddress).join(', ')}</span>
        </div>
    );
}

function MessageItem({
    message,
    expanded,
    onToggle,
    ownEmails,
    showImages,
    onReply,
}: {
    message: MessageDetail;
    expanded: boolean;
    onToggle: () => void;
    ownEmails: string[];
    showImages: boolean;
    onReply: (mode: ReplyMode, message: MessageDetail) => void;
}) {
    const [details, setDetails] = useState(false);
    const sender = message.from;
    const name = displayName(sender);
    const mine = !!sender && ownEmails.includes(sender.email.toLowerCase());
    const toLabel = message.to.length === 0 ? '' : message.to.map((a) => (ownEmails.includes(a.email.toLowerCase()) ? 'mí' : displayName(a))).join(', ');
    const avatar = <Avatar name={name} color={colorFor(sender?.email ?? name)} size={40} />;
    const snippet = (message.text ?? '').replace(/\s+/g, ' ').slice(0, 160);

    if (!expanded) {
        return (
            <article className="border-t border-line first:border-t-0" aria-label={`Mensaje de ${name}, plegado`}>
                <button type="button" onClick={onToggle} className={`flex w-full items-center gap-4 px-4 py-3 text-left hover:bg-row-hover sm:px-6 ${focusRing}`}>
                    {avatar}
                    <span className="w-36 shrink-0 truncate text-sm font-medium">{mine ? 'yo' : name}</span>
                    <span className="min-w-0 flex-1 truncate text-sm text-[#5f6368]">{snippet}</span>
                    {message.attachments.length > 0 && <Icon name="attach_file" size={18} className="text-[#5f6368]" />}
                    <span className="shrink-0 text-xs text-[#5f6368]">{formatListDate(message.date)}</span>
                </button>
            </article>
        );
    }

    return (
        <article className="border-t border-line px-4 py-4 first:border-t-0 sm:px-6" aria-label={`Mensaje de ${name}`}>
            <header className="flex items-start gap-4">
                {avatar}
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-baseline gap-x-2">
                        <button type="button" onClick={onToggle} className={`text-sm font-bold hover:underline ${focusRing}`} title="Plegar mensaje">{name}</button>
                        {sender && <span className="min-w-0 truncate text-xs text-[#5f6368]">&lt;{sender.email}&gt;</span>}
                    </div>
                    <button type="button" aria-expanded={details} onClick={() => setDetails((d) => !d)} className={`flex items-center text-xs text-[#5f6368] ${focusRing}`}>
                        <span className="truncate">para {toLabel || 'ti'}</span>
                        <Icon name="arrow_drop_down" size={18} />
                    </button>
                    {details && (
                        <div className="mt-1 mb-1 max-w-xl space-y-0.5 rounded-lg border border-line bg-white p-3 text-xs shadow-sm">
                            {sender && <AddressLine label="de:" list={[sender]} />}
                            <AddressLine label="para:" list={message.to} />
                            <AddressLine label="cc:" list={message.cc} />
                            {message.reply_to && <AddressLine label="resp.:" list={[message.reply_to]} />}
                            <div className="flex gap-2"><span className="w-8 shrink-0 text-right text-[#5f6368]">fecha:</span>{formatFullDate(message.date)}</div>
                            <div className="flex gap-2"><span className="w-8 shrink-0 text-right text-[#5f6368]">asunto:</span>{message.subject}</div>
                        </div>
                    )}
                </div>
                <div className="flex shrink-0 items-center">
                    <span className="mr-1 hidden text-xs text-[#5f6368] sm:inline" title={formatFullDate(message.date)}>{formatFullDate(message.date).replace(/\s\(.*\)$/, '')}</span>
                    <IconButton
                        icon="star"
                        fill={message.is_flagged}
                        label={message.is_flagged ? 'Quitar destacado' : 'Destacar'}
                        aria-pressed={message.is_flagged}
                        className={message.is_flagged ? 'text-[#f4b400]' : ''}
                        onClick={() => {
                            const t = useMail.getState().thread;
                            void useMail.getState().perform({ conversationIds: t.id ? [t.id] : [], messageIds: [message.id], action: message.is_flagged ? 'unstar' : 'star' });
                        }}
                    />
                    <IconButton icon="reply" label="Responder" onClick={() => onReply('reply', message)} />
                    <Menu
                        label="Más"
                        align="right"
                        trigger={({ toggle, open }) => <IconButton icon="more_vert" label="Más" aria-haspopup="menu" aria-expanded={open} onClick={toggle} />}
                    >
                        {(close) => (
                            <>
                                <MenuItem onClick={() => { close(); onReply('reply', message); }}>Responder</MenuItem>
                                <MenuItem onClick={() => { close(); onReply('reply_all', message); }}>Responder a todos</MenuItem>
                                <MenuItem onClick={() => { close(); onReply('forward', message); }}>Reenviar</MenuItem>
                            </>
                        )}
                    </Menu>
                </div>
            </header>

            <div className="mt-2 sm:ml-14">
                {message.remote_images_blocked && !showImages && (
                    <div role="status" className="mb-2 flex flex-wrap items-center gap-x-2 rounded-lg bg-[#f2f6fc] px-3 py-2 text-sm text-[#444746]">
                        <Icon name="hide_image" size={18} />
                        Las imágenes están ocultas <span aria-hidden="true">·</span>
                        <button type="button" onClick={() => void useMail.getState().openThread(useMail.getState().thread.id!, { showImages: true })} className={`font-medium text-accent hover:underline ${focusRing}`}>
                            Mostrar imágenes
                        </button>
                    </div>
                )}
                <MessageFrame html={message.html} text={message.text} allowRemoteImages={showImages} title={`Contenido del mensaje de ${name}`} />
                {message.attachments.length > 0 && (
                    <section aria-label="Adjuntos" className="mt-4 border-t border-line pt-3">
                        <h3 className="mb-2 text-xs text-[#5f6368]">{message.attachments.length} adjunto{message.attachments.length === 1 ? '' : 's'}</h3>
                        <div className="flex flex-wrap gap-3">
                            {message.attachments.map((a) => (
                                <AttachmentCard key={a.index} attachment={a} />
                            ))}
                        </div>
                    </section>
                )}
            </div>
        </article>
    );
}

/** Reply composer at the end of the thread (can be popped out to a floating window). */
function InlineReply({ init, onClose }: { init: ComposeInit; onClose: () => void }) {
    const [to, setTo] = useState(init.to ?? []);
    const [cc, setCc] = useState(init.cc ?? []);
    const [html, setHtml] = useState(init.html ?? '');
    const toast = useUi((s) => s.toast);

    const send = () => {
        if (to.length === 0) {
            toast('Añade al menos un destinatario.', { kind: 'error' });
            return;
        }
        if (init.accountId === null) return;
        queueSend(
            { account_id: init.accountId, mode: init.mode, source_message_id: init.sourceMessageId, to, cc, bcc: [], subject: init.subject ?? '', html },
            [],
        );
        onClose();
    };

    return (
        <div role="form" aria-label="Respuesta en línea" onKeyDown={(e) => { if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); send(); } }} className="mx-4 my-4 overflow-hidden rounded-2xl border border-[#c4c7c5] shadow-sm sm:mx-6 sm:ml-20">
            <RecipientInput label="Para" values={to} onChange={setTo} />
            {cc.length > 0 && <RecipientInput label="Cc" values={cc} onChange={setCc} />}
            <RichEditor initialHtml={html} onChange={setHtml} autoFocus className="max-h-96" label="Respuesta" />
            <div className="flex items-center gap-1 px-3 pb-3">
                <button type="button" onClick={send} className={`h-9 rounded-full bg-accent px-5 text-sm font-medium text-white hover:bg-[#0a4cb8] ${focusRing}`}>Enviar</button>
                <span className="flex-1" />
                <IconButton
                    icon="open_in_new"
                    label="Abrir en ventana de redacción"
                    onClick={() => {
                        useUi.getState().openCompose({ ...init, to, cc, html });
                        onClose();
                    }}
                />
                <IconButton icon="delete" label="Descartar respuesta" onClick={onClose} />
            </div>
        </div>
    );
}

export function ThreadView() {
    const thread = useMail((s) => s.thread);
    const accounts = useMail((s) => s.accounts);
    const folders = useMail((s) => s.folders);
    const view = useMail((s) => s.route.view);
    const row = useMail((s) => s.list.items.find((c) => c.id === s.thread.id));
    const [expanded, setExpanded] = useState<Set<number>>(new Set());
    const [reply, setReply] = useState<ComposeInit | null>(null);
    const ownEmails = useMemo(() => accounts.map((a) => a.email.toLowerCase()), [accounts]);
    const messages = thread.messages;

    // Initially unfolded: the latest message and every unread one.
    const key = `${thread.id}:${messages.length === 0 ? 0 : 1}`;
    useEffect(() => {
        if (messages.length === 0) return;
        setExpanded(new Set(messages.filter((m, i) => i === messages.length - 1 || !m.is_seen).map((m) => m.id)));
        setReply(null);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key]);

    // Messages that arrive unread (and get marked read optimistically) keep their expanded state through `expanded`.
    const startReply = (mode: ReplyMode, message: MessageDetail) => setReply(buildReply(message, mode, accounts));

    // Reply / reply all / forward requested from the keyboard (r, a, f).
    const replyRequest = useUi((s) => s.replyRequest);
    useEffect(() => {
        const latest = useMail.getState().thread.messages.at(-1);
        if (replyRequest && latest) startReply(replyRequest.mode, latest);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [replyRequest?.nonce]);

    const run = async (action: MessageAction, target?: { role: 'inbox' | 'archive' | 'junk' | 'trash' }) => {
        if (thread.id === null) return;
        await useMail.getState().perform({
            conversationIds: [thread.id],
            messageIds: messages.map((m) => m.id),
            action,
            targetFolderId: target ? folders.find((f) => f.account_id === messages[0]?.account_id && f.role === target.role)?.id : undefined,
            successText: successText(action, 1),
        });
    };
    // Leave first (optimistic): the row is already gone from the list.
    const leaving = (action: MessageAction) => {
        void run(action);
        closeConversation();
    };

    const subject = (messages[0]?.subject ?? row?.subject ?? '').replace(/^\s*(re|fwd?|rv)\s*:\s*/i, '');
    const last = messages[messages.length - 1];

    let body;
    if (thread.status === 'loading' && messages.length === 0) {
        body = <div className="space-y-4 p-8" aria-busy="true" aria-label="Cargando conversación">{[1, 2, 3].map((i) => <div key={i} className="h-20 animate-pulse rounded-lg bg-gray-100" />)}</div>;
    } else if (thread.status === 'error') {
        body = (
            <div role="alert" className="flex flex-col items-center gap-3 py-20 text-center">
                <Icon name="error" size={48} className="text-[#b3261e]" />
                <p>No se pudo abrir la conversación: {thread.error}</p>
                <button type="button" onClick={() => thread.id && void useMail.getState().openThread(thread.id)} className="rounded-full border border-[#747775] px-5 py-1.5 text-sm font-medium text-accent hover:bg-accent-soft">Reintentar</button>
            </div>
        );
    } else {
        body = (
            <>
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 pt-3 pb-4 sm:pr-6 sm:pl-[72px]">
                    <h1 className="text-[22px] leading-7 font-normal">{subject || '(sin asunto)'}</h1>
                    {row?.labels.map((l) => <LabelChip key={l.folder_id} name={l.name} />)}
                </div>
                <div>
                    {messages.map((m) => (
                        <MessageItem
                            key={m.id}
                            message={m}
                            expanded={expanded.has(m.id)}
                            onToggle={() => setExpanded((s) => { const n = new Set(s); if (n.has(m.id)) n.delete(m.id); else n.add(m.id); return n; })}
                            ownEmails={ownEmails}
                            showImages={thread.showImages}
                            onReply={startReply}
                        />
                    ))}
                </div>
                {reply ? (
                    <InlineReply key={`${reply.mode}-${reply.sourceMessageId}`} init={reply} onClose={() => setReply(null)} />
                ) : (
                    last && (
                        <div className="flex flex-wrap gap-3 px-4 py-6 sm:pl-[72px]">
                            {([['reply', 'Responder', 'reply'], ['reply_all', 'Responder a todos', 'reply_all'], ['forward', 'Reenviar', 'forward']] as const).map(([mode, label, icon]) => (
                                <button key={mode} type="button" onClick={() => startReply(mode, last)} className={`flex h-10 items-center gap-2 rounded-full border border-[#747775] px-5 text-sm font-medium text-[#444746] hover:bg-row-hover ${focusRing}`}>
                                    <Icon name={icon} size={18} /> {label}
                                </button>
                            ))}
                        </div>
                    )
                )}
            </>
        );
    }

    return (
        <div className="flex h-full min-h-0 flex-col">
            <div role="toolbar" aria-label="Acciones de la conversación" className="flex h-12 shrink-0 items-center gap-1 px-2 sm:px-4">
                <IconButton icon="arrow_back" label="Volver a la lista (u)" onClick={closeConversation} />
                <span className="mx-1 h-5 w-px bg-line" aria-hidden="true" />
                <IconButton icon="archive" label="Archivar (e)" onClick={() => leaving('archive')} />
                <IconButton icon="report" label={view === 'spam' ? 'No es spam' : 'Marcar como spam (!)'} onClick={() => leaving(view === 'spam' ? 'not_spam' : 'spam')} />
                <IconButton icon={view === 'trash' ? 'delete_forever' : 'delete'} label={view === 'trash' ? 'Eliminar definitivamente' : 'Eliminar (#)'} onClick={() => leaving(view === 'trash' ? 'delete_forever' : 'trash')} />
                <span className="mx-1 h-5 w-px bg-line" aria-hidden="true" />
                <IconButton icon="mark_email_unread" label="Marcar como no leído" onClick={() => { void run('unread'); closeConversation(); }} />
                <Menu label="Mover a" trigger={({ toggle, open }) => <IconButton icon="drive_file_move" label="Mover a" aria-haspopup="menu" aria-expanded={open} onClick={toggle} />}>
                    {(close) => (
                        <>
                            <div className="px-4 pb-1 text-xs text-[#5f6368]">Mover a</div>
                            {([['inbox', 'Recibidos'], ['archive', 'Archivo'], ['junk', 'Spam'], ['trash', 'Papelera']] as const).map(([role, label]) => (
                                <MenuItem key={role} onClick={() => { close(); void run('move', { role }); closeConversation(); }}>{label}</MenuItem>
                            ))}
                        </>
                    )}
                </Menu>
                <Menu label="Etiquetas" trigger={({ toggle, open }) => <IconButton icon="label" label="Etiquetar como" aria-haspopup="menu" aria-expanded={open} onClick={toggle} />}>
                    {(close) => {
                        const names = [...new Set(folders.filter((f) => f.role === null && f.account_id === messages[0]?.account_id).map((f) => f.name))];
                        return (
                            <>
                                <div className="px-4 pb-1 text-xs text-[#5f6368]">Etiquetar como</div>
                                {names.length === 0 && <div className="px-4 py-1 text-[#5f6368]">No hay etiquetas</div>}
                                {names.map((n) => {
                                    const has = !!row?.labels.some((l) => l.name === n);
                                    return (
                                        <MenuItem key={n} checked={has} onClick={() => { close(); if (row) void actOnConversations([row], has ? 'unlabel' : 'label', { labelName: n }, { quiet: true }); }}>
                                            <span className="mr-2 inline-block size-2.5 rounded-full align-middle" style={{ background: labelColor(n) }} />{n}
                                        </MenuItem>
                                    );
                                })}
                            </>
                        );
                    }}
                </Menu>
            </div>
            <div className="thin-scroll min-h-0 flex-1 overflow-y-auto">{body}</div>
        </div>
    );
}
