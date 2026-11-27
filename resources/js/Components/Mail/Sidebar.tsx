import { usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { api } from '@/lib/api';
import { labelColor } from '@/lib/actions';
import { startCompose } from '@/lib/compose';
import { goTo } from '@/lib/nav';
import { unseenByRole } from '@/store/logic';
import { errorMessage, useMail } from '@/store/mail';
import { useUi } from '@/store/ui';
import type { MailView } from '@/types/mail';
import { Icon, IconButton, Menu, MenuItem, focusRing } from './ui';

const VIEW_ITEMS: { view: MailView; label: string; icon: string }[] = [
    { view: 'inbox', label: 'Recibidos', icon: 'inbox' },
    { view: 'starred', label: 'Destacados', icon: 'star' },
    { view: 'sent', label: 'Enviados', icon: 'send' },
    { view: 'drafts', label: 'Borradores', icon: 'draft' },
    { view: 'all', label: 'Todos', icon: 'mail' },
    { view: 'spam', label: 'Spam', icon: 'report' },
    { view: 'trash', label: 'Papelera', icon: 'delete' },
];

function NavItem({ active, icon, label, count, onClick, color, expanded }: { active: boolean; icon: string; label: string; count?: number; onClick: () => void; color?: string; expanded: boolean }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-current={active ? 'page' : undefined}
            title={label}
            className={`flex h-8 w-full items-center gap-[18px] rounded-r-2xl pr-3 pl-6 text-sm text-[#1f1f1f] ${active ? 'bg-accent-soft font-bold' : 'hover:bg-black/6'} ${expanded ? '' : 'lg:mx-auto lg:w-8 lg:justify-center lg:rounded-full lg:px-0'} ${focusRing}`}
        >
            <Icon name={icon} size={20} fill={active || icon === 'label'} style={color ? { color } : undefined} />
            <span className={`flex-1 truncate text-left ${expanded ? '' : 'lg:hidden'}`}>{label}</span>
            {!!count && <span className={`text-xs font-medium ${expanded ? '' : 'lg:hidden'}`}>{count}</span>}
        </button>
    );
}

export function Sidebar() {
    const { accounts, folders, route } = useMail();
    const onInbox = /^\/mail\/?(\?|$)/.test(usePage().url);
    const open = useUi((s) => s.sidebarOpen);
    const setOpen = useUi((s) => s.setSidebarOpen);
    const toast = useUi((s) => s.toast);
    const [creating, setCreating] = useState(false);
    const [name, setName] = useState('');
    const [labelAccount, setLabelAccount] = useState<number | null>(null);

    const closeOnMobile = () => {
        if (window.innerWidth < 1024) setOpen(false);
    };
    const go = (partial: Parameters<typeof goTo>[0]) => {
        goTo({ accountId: route.accountId, ...partial });
        closeOnMobile();
    };

    const counts: Partial<Record<MailView, number>> = {
        inbox: unseenByRole(folders, 'inbox', route.accountId),
        spam: unseenByRole(folders, 'junk', route.accountId),
        drafts: folders.filter((f) => f.role === 'drafts' && (!route.accountId || f.account_id === route.accountId)).reduce((n, f) => n + f.total_count, 0),
    };

    const labels = folders.filter((f) => f.role === null && (!route.accountId || f.account_id === route.accountId));
    const currentAccount = accounts.find((a) => a.id === route.accountId);
    const multi = accounts.length > 1;

    const createLabel = async (e: FormEvent) => {
        e.preventDefault();
        const trimmed = name.trim();
        const accountId = route.accountId ?? labelAccount ?? accounts[0]?.id;
        if (!trimmed || !accountId) return;
        try {
            await api.createLabel(accountId, trimmed);
            await useMail.getState().refreshFolders();
            setName('');
            setCreating(false);
        } catch (err) {
            toast(`No se pudo crear la etiqueta: ${errorMessage(err)}`, { kind: 'error' });
        }
    };

    return (
        <>
            {open && <div className="fixed inset-0 z-30 bg-black/30 lg:hidden" onClick={() => setOpen(false)} aria-hidden="true" />}
            <nav
                aria-label="Carpetas y etiquetas"
                className={`thin-scroll fixed inset-y-0 left-0 z-40 flex w-72 shrink-0 flex-col overflow-y-auto bg-surface pt-3 pb-4 transition-transform lg:static lg:z-auto lg:translate-x-0 lg:pt-1 ${open ? 'translate-x-0 lg:w-64' : '-translate-x-full lg:w-[72px]'}`}
            >
                <div className={`pt-1 pr-3 pb-4 pl-2 ${open ? '' : 'lg:px-2'}`}>
                    <button
                        type="button"
                        onClick={() => {
                            startCompose();
                            closeOnMobile();
                        }}
                        aria-keyshortcuts="c"
                        title="Redactar"
                        className={`flex h-14 items-center gap-4 rounded-2xl bg-compose px-5 text-sm font-medium text-compose-ink transition-shadow hover:shadow-[0_1px_3px_0_rgba(60,64,67,.3),0_4px_8px_3px_rgba(60,64,67,.15)] ${open ? '' : 'lg:w-14 lg:justify-center lg:px-0'} ${focusRing}`}
                    >
                        <Icon name="edit" size={24} />
                        <span className={open ? '' : 'lg:hidden'}>Redactar</span>
                    </button>
                </div>

                {multi && open && (
                    <div className="px-3 pb-3">
                        <Menu
                            label="Cuenta"
                            trigger={({ toggle, open: isOpen }) => (
                                <button type="button" onClick={toggle} aria-haspopup="menu" aria-expanded={isOpen} className={`flex w-full items-center gap-2 rounded-lg border border-[#c4c7c5] px-3 py-1.5 text-sm ${focusRing}`}>
                                    <span className="h-2.5 w-2.5 rounded-full" style={{ background: currentAccount?.color ?? '#5f6368' }} aria-hidden="true" />
                                    <span className="flex-1 truncate text-left">{currentAccount ? currentAccount.name : 'Todas las cuentas'}</span>
                                    <Icon name="expand_more" size={18} />
                                </button>
                            )}
                        >
                            {(close) => (
                                <>
                                    <MenuItem checked={!route.accountId} onClick={() => { close(); go({ accountId: null, view: route.view }); }}>
                                        Todas las cuentas (bandeja unificada)
                                    </MenuItem>
                                    {accounts.map((a) => (
                                        <MenuItem key={a.id} checked={route.accountId === a.id} onClick={() => { close(); go({ accountId: a.id, view: route.view }); }}>
                                            {a.name} <span className="text-xs text-ink-muted">{a.email}</span>
                                        </MenuItem>
                                    ))}
                                </>
                            )}
                        </Menu>
                    </div>
                )}

                <ul className="pr-3">
                    {VIEW_ITEMS.map(({ view, label, icon }) => (
                        <li key={view}>
                            <NavItem expanded={open} active={onInbox && route.view === view && !route.folderId} icon={icon} label={label} count={counts[view]} onClick={() => go({ view })} />
                        </li>
                    ))}
                </ul>

                <div className={`mt-4 flex items-center justify-between pr-2 pl-6 ${open ? '' : 'lg:hidden'}`}>
                    <h2 className="text-sm font-medium">Etiquetas</h2>
                    <IconButton icon="add" label="Crear etiqueta nueva" iconSize={18} className="h-8 w-8" onClick={() => setCreating((c) => !c)} />
                </div>

                {creating && open && (
                    <form onSubmit={createLabel} className="mx-3 mt-1 mb-2 space-y-2 rounded-2xl bg-white p-3 shadow-sm">
                        <label className="block text-xs text-ink-muted">
                            Nombre de la etiqueta
                            <input autoFocus value={name} onChange={(e) => setName(e.target.value)} maxLength={60} className="mt-1 w-full rounded border border-[#747775] px-2 py-1.5 text-sm text-ink outline-none focus:border-accent focus:ring-1 focus:ring-accent" />
                        </label>
                        {multi && !route.accountId && (
                            <label className="block text-xs text-ink-muted">
                                Cuenta
                                <select value={labelAccount ?? accounts[0]?.id} onChange={(e) => setLabelAccount(Number(e.target.value))} className="mt-1 w-full rounded border border-[#747775] px-2 py-1.5 text-sm text-ink">
                                    {accounts.map((a) => (
                                        <option key={a.id} value={a.id}>{a.name}</option>
                                    ))}
                                </select>
                            </label>
                        )}
                        <div className="flex justify-end gap-2">
                            <button type="button" onClick={() => setCreating(false)} className="rounded-full px-3 py-1 text-sm text-accent hover:bg-accent-soft">Cancelar</button>
                            <button type="submit" disabled={!name.trim()} className="rounded-full bg-accent px-4 py-1 text-sm text-white disabled:opacity-50">Crear</button>
                        </div>
                    </form>
                )}

                <ul className="pr-3">
                    {labels.length === 0 && !creating && open && <li className="pl-6 text-xs text-ink-muted">Aún no tienes etiquetas</li>}
                    {labels.map((f) => {
                        const account = accounts.find((a) => a.id === f.account_id);
                        return (
                            <li key={f.id}>
                                <NavItem
                                    expanded={open}
                                    active={onInbox && route.folderId === f.id}
                                    icon="label"
                                    label={multi && !route.accountId ? `${f.name} · ${account?.name ?? ''}` : f.name}
                                    color={labelColor(f.name)}
                                    onClick={() => go({ folderId: f.id, accountId: f.account_id })}
                                />
                            </li>
                        );
                    })}
                </ul>
            </nav>
        </>
    );
}
