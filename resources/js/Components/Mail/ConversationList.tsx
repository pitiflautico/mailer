import { useEffect, useMemo, useRef } from 'react';
import { actOnConversations, currentTargets, labelColor } from '@/lib/actions';
import { categorize, CATEGORIES, type Category } from '@/lib/categories';
import { openRow } from '@/lib/openRow';
import { useMail } from '@/store/mail';
import { useUi } from '@/store/ui';
import type { ConversationSummary, FolderRole } from '@/types/mail';
import { ConversationRow } from './ConversationRow';
import { Icon, IconButton, Menu, MenuItem, focusRing } from './ui';

const MOVE_TARGETS: { role: FolderRole; label: string }[] = [
    { role: 'inbox', label: 'Recibidos' },
    { role: 'archive', label: 'Archivo' },
    { role: 'junk', label: 'Spam' },
    { role: 'trash', label: 'Papelera' },
];

const EMPTY_TEXT: Record<string, string> = {
    inbox: 'No hay nada en Recibidos. ¡Todo al día!',
    starred: 'No hay conversaciones destacadas. Marca con la estrella lo importante.',
    unread: 'No tienes correos sin leer.',
    sent: 'No hay mensajes enviados.',
    drafts: 'No tienes borradores.',
    all: 'No hay mensajes.',
    spam: '¡Enhorabuena, no hay spam!',
    trash: 'La papelera está vacía.',
};

function Skeleton() {
    return (
        <ul aria-busy="true" aria-label="Cargando conversaciones">
            {Array.from({ length: 12 }, (_, i) => (
                <li key={i} className="flex h-10 animate-pulse items-center gap-4 border-b border-line/70 px-4">
                    <div className="size-4 rounded bg-gray-200" />
                    <div className="size-4 rounded bg-gray-200" />
                    <div className="h-3 w-40 rounded bg-gray-200" />
                    <div className="h-3 flex-1 rounded bg-gray-100" style={{ maxWidth: `${50 + ((i * 37) % 40)}%` }} />
                    <div className="h-3 w-10 rounded bg-gray-200" />
                </li>
            ))}
        </ul>
    );
}

function Toolbar({ items }: { items: ConversationSummary[] }) {
    const selected = useMail((s) => s.selected);
    const view = useMail((s) => s.route.view);
    const folders = useMail((s) => s.folders);
    const syncing = useMail((s) => s.syncing);
    const select = useMail((s) => s.select);
    const count = selected.size;
    const all = items.length > 0 && count === items.length;
    const chosen = items.filter((c) => selected.has(c.id));
    const checkbox = useRef<HTMLInputElement>(null);
    useEffect(() => {
        if (checkbox.current) checkbox.current.indeterminate = count > 0 && !all;
    }, [count, all]);

    const labelNames = useMemo(() => {
        const accountIds = new Set(chosen.map((c) => c.account_id));
        return [...new Set(folders.filter((f) => f.role === null && (accountIds.size === 0 || accountIds.has(f.account_id))).map((f) => f.name))];
    }, [folders, chosen]);

    const run = (action: Parameters<typeof actOnConversations>[1], target?: Parameters<typeof actOnConversations>[2]) => void actOnConversations(currentTargets(), action, target);
    const anyUnread = chosen.some((c) => !c.is_seen);

    return (
        <div role="toolbar" aria-label="Acciones de la lista" className="flex h-12 shrink-0 items-center gap-1 px-4 text-[#444746]">
            <label className="flex h-10 w-10 cursor-pointer items-center justify-center rounded-full hover:bg-black/8" title={all ? 'Deseleccionar todo' : 'Seleccionar todo'}>
                <input
                    ref={checkbox}
                    type="checkbox"
                    checked={all}
                    onChange={() => select(all || count > 0 ? { type: 'clear' } : { type: 'all', ids: items.map((c) => c.id) })}
                    aria-label="Seleccionar todo"
                    className="size-[18px] cursor-pointer accent-accent"
                />
            </label>
            <IconButton icon="refresh" label="Actualizar" onClick={() => void useMail.getState().sync()} disabled={syncing} className={syncing ? '[&_span]:animate-spin' : ''} />
            {count === 0 ? (
                <span className="ml-2 text-xs text-[#5f6368]">{items.length > 0 ? `${items.length} conversaciones cargadas` : ''}</span>
            ) : (
                <>
                    <span className="mx-2 h-5 w-px bg-line" aria-hidden="true" />
                    <IconButton icon="archive" label="Archivar" onClick={() => run('archive')} />
                    <IconButton icon="report" label={view === 'spam' ? 'No es spam' : 'Marcar como spam'} onClick={() => run(view === 'spam' ? 'not_spam' : 'spam')} />
                    <IconButton icon={view === 'trash' ? 'delete_forever' : 'delete'} label={view === 'trash' ? 'Eliminar definitivamente' : 'Eliminar'} onClick={() => run(view === 'trash' ? 'delete_forever' : 'trash')} />
                    <span className="mx-1 h-5 w-px bg-line" aria-hidden="true" />
                    <IconButton icon={anyUnread ? 'drafts' : 'mark_email_unread'} label={anyUnread ? 'Marcar como leído' : 'Marcar como no leído'} onClick={() => run(anyUnread ? 'read' : 'unread', undefined)} />
                    <Menu
                        label="Mover a"
                        trigger={({ toggle, open }) => <IconButton icon="drive_file_move" label="Mover a" aria-haspopup="menu" aria-expanded={open} onClick={toggle} />}
                    >
                        {(close) => (
                            <>
                                <div className="px-4 pb-1 text-xs text-[#5f6368]">Mover a</div>
                                {MOVE_TARGETS.map((t) => (
                                    <MenuItem key={t.role} onClick={() => { close(); run('move', { role: t.role }); }}>
                                        {t.label}
                                    </MenuItem>
                                ))}
                            </>
                        )}
                    </Menu>
                    <Menu
                        label="Etiquetas"
                        trigger={({ toggle, open }) => <IconButton icon="label" label="Etiquetar como" aria-haspopup="menu" aria-expanded={open} onClick={toggle} />}
                    >
                        {(close) => (
                            <>
                                <div className="px-4 pb-1 text-xs text-[#5f6368]">Etiquetar como</div>
                                {labelNames.length === 0 && <div className="px-4 py-1 text-[#5f6368]">No hay etiquetas</div>}
                                {labelNames.map((name) => {
                                    const has = chosen.every((c) => c.labels.some((l) => l.name.toLowerCase() === name.toLowerCase()));
                                    return (
                                        <MenuItem key={name} checked={has} onClick={() => { close(); run(has ? 'unlabel' : 'label', { labelName: name }); }}>
                                            <span className="mr-2 inline-block size-2.5 rounded-full align-middle" style={{ background: labelColor(name) }} />
                                            {name}
                                        </MenuItem>
                                    );
                                })}
                            </>
                        )}
                    </Menu>
                    <span className="ml-2 hidden text-sm sm:inline">{count} seleccionada{count === 1 ? '' : 's'}</span>
                </>
            )}
        </div>
    );
}

function CategoryTabs({ value, onChange, items }: { value: Category; onChange: (c: Category) => void; items: ConversationSummary[] }) {
    return (
        <div role="tablist" aria-label="Categorías" className="flex h-12 shrink-0 border-b border-line">
            {CATEGORIES.map((cat) => {
                const active = value === cat.key;
                const unread = items.filter((c) => !c.is_seen && categorize(c) === cat.key).length;
                return (
                    <button
                        key={cat.key}
                        type="button"
                        role="tab"
                        aria-selected={active}
                        onClick={() => onChange(cat.key)}
                        className={`relative flex min-w-0 flex-1 items-center justify-center gap-3 px-3 text-sm font-medium sm:max-w-60 md:justify-start md:px-4 ${active ? '' : 'text-[#444746] hover:bg-black/5'} ${focusRing}`}
                        style={active ? { color: cat.color } : undefined}
                    >
                        <Icon name={cat.icon} size={20} fill={active} />
                        <span className="hidden truncate sm:inline">{cat.label}</span>
                        {unread > 0 && !active && (
                            <span className="hidden rounded-full px-2 py-0.5 text-xs text-white lg:inline" style={{ background: cat.color }}>
                                {unread} nuevo{unread === 1 ? '' : 's'}
                            </span>
                        )}
                        {active && <span className="absolute inset-x-0 bottom-0 h-[3px] rounded-t" style={{ background: cat.color }} />}
                    </button>
                );
            })}
        </div>
    );
}

export function ConversationList() {
    const { list, selected, cursorId, route, accounts } = useMail();
    const scroller = useRef<HTMLDivElement>(null);
    const sentinel = useRef<HTMLDivElement>(null);
    const category = useUi((s) => s.category);
    const setCategory = useUi((s) => s.setCategory);

    const tabsVisible = route.view === 'inbox' && !route.folderId && !route.q;
    const visible = useMemo(() => (tabsVisible ? list.items.filter((c) => categorize(c) === category) : list.items), [list.items, tabsVisible, category]);
    const ownEmails = useMemo(() => accounts.map((a) => a.email), [accounts]);

    // Infinite scroll: load the next page when the sentinel gets close to the viewport.
    useEffect(() => {
        const node = sentinel.current;
        if (!node || typeof IntersectionObserver === 'undefined') return;
        const observer = new IntersectionObserver((entries) => entries[0]?.isIntersecting && void useMail.getState().loadMore(), { root: scroller.current, rootMargin: '300px' });
        observer.observe(node);
        return () => observer.disconnect();
    }, [list.nextCursor, list.items.length, visible.length]);

    // Keep the keyboard cursor in view.
    useEffect(() => {
        if (cursorId === null) return;
        scroller.current?.querySelector(`[data-conversation="${cursorId}"]`)?.scrollIntoView({ block: 'nearest' });
    }, [cursorId]);

    const open = (c: ConversationSummary) => void openRow(c, route.view);

    let body;
    if (list.status === 'loading') body = <Skeleton />;
    else if (list.status === 'error') {
        body = (
            <div role="alert" className="flex flex-col items-center gap-3 py-20 text-center">
                <Icon name="error" size={48} className="text-[#b3261e]" />
                <p className="text-[#444746]">No se pudieron cargar los correos: {list.error}</p>
                <button type="button" onClick={() => void useMail.getState().loadList()} className="rounded-full border border-[#747775] px-5 py-1.5 text-sm font-medium text-accent hover:bg-accent-soft">
                    Reintentar
                </button>
            </div>
        );
    } else if (visible.length === 0) {
        body = (
            <div className="flex flex-col items-center gap-3 py-24 text-center text-[#5f6368]">
                <Icon name={route.q ? 'search_off' : 'inbox'} size={64} className="text-[#c4c7c5]" />
                <p>{route.q ? `No se ha encontrado nada para "${route.q}".` : tabsVisible && list.items.length > 0 ? 'No hay mensajes en esta pestaña.' : (EMPTY_TEXT[route.view] ?? 'No hay mensajes.')}</p>
            </div>
        );
    } else {
        body = (
            <ul aria-label="Conversaciones">
                {visible.map((c) => (
                    <ConversationRow
                        key={c.id}
                        conversation={c}
                        selected={selected.has(c.id)}
                        cursor={cursorId === c.id}
                        view={route.view}
                        ownEmails={ownEmails}
                        onOpen={open}
                    />
                ))}
            </ul>
        );
    }

    return (
        <div className="flex h-full min-h-0 flex-col">
            <Toolbar items={visible} />
            {tabsVisible && <CategoryTabs value={category} onChange={setCategory} items={list.items} />}
            <div ref={scroller} className="thin-scroll min-h-0 flex-1 overflow-y-auto">
                {body}
                <div ref={sentinel} className="h-px" />
                {list.status === 'loadingMore' && <div className="py-3 text-center text-sm text-[#5f6368]">Cargando más…</div>}
            </div>
        </div>
    );
}
