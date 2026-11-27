import { Archive, ChevronDown, File, Inbox, MailQuestion, OctagonAlert, Pencil, Plus, Send, Star, Tag, Trash2, type LucideIcon } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { api } from '@/lib/api';
import { labelColor } from '@/lib/actions';
import { startCompose } from '@/lib/compose';
import { goTo } from '@/lib/nav';
import { unseenByRole } from '@/store/logic';
import { errorMessage, useMail } from '@/store/mail';
import { useUi } from '@/store/ui';
import type { MailView } from '@/types/mail';
import { Menu, MenuItem, focusRing } from './ui';

const VIEW_ITEMS: { view: MailView; label: string; icon: LucideIcon }[] = [
    { view: 'inbox', label: 'Recibidos', icon: Inbox },
    { view: 'starred', label: 'Destacados', icon: Star },
    { view: 'sent', label: 'Enviados', icon: Send },
    { view: 'drafts', label: 'Borradores', icon: File },
    { view: 'all', label: 'Todos', icon: Archive },
    { view: 'spam', label: 'Spam', icon: OctagonAlert },
    { view: 'trash', label: 'Papelera', icon: Trash2 },
];

function NavItem({ active, icon: Icon, label, count, onClick, color }: { active: boolean; icon?: LucideIcon; label: string; count?: number; onClick: () => void; color?: string }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-current={active ? 'page' : undefined}
            className={`flex h-8 w-full items-center gap-4 rounded-r-full pr-3 pl-6 text-sm ${active ? 'bg-accent-soft font-bold' : 'hover:bg-black/6'} ${focusRing}`}
        >
            {Icon ? <Icon size={18} aria-hidden="true" /> : <Tag size={18} aria-hidden="true" style={{ color }} fill={color} />}
            <span className="flex-1 truncate text-left">{label}</span>
            {!!count && <span className="text-xs font-medium">{count}</span>}
        </button>
    );
}

export function Sidebar() {
    const { accounts, folders, route } = useMail();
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
    };
    const draftTotal = folders.filter((f) => f.role === 'drafts' && (!route.accountId || f.account_id === route.accountId)).reduce((n, f) => n + f.total_count, 0);
    counts.drafts = draftTotal;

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
                className={`fixed inset-y-0 left-0 z-40 flex w-72 shrink-0 flex-col overflow-y-auto bg-surface pt-3 pb-4 transition-transform lg:static lg:z-auto lg:translate-x-0 lg:pt-0 ${open ? 'translate-x-0' : '-translate-x-full lg:hidden'}`}
            >
                <div className="px-3 pt-1 pb-3">
                    <button
                        type="button"
                        onClick={() => {
                            startCompose();
                            closeOnMobile();
                        }}
                        aria-keyshortcuts="c"
                        className={`flex h-14 items-center gap-3 rounded-2xl bg-[#c2e7ff] px-5 text-sm font-medium text-[#001d35] shadow-sm hover:shadow-md ${focusRing}`}
                    >
                        <Pencil size={20} aria-hidden="true" /> Redactar
                    </button>
                </div>

                {multi && (
                    <div className="px-3 pb-2">
                        <Menu
                            label="Cuenta"
                            trigger={({ toggle, open: isOpen }) => (
                                <button type="button" onClick={toggle} aria-haspopup="menu" aria-expanded={isOpen} className={`flex w-full items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm ${focusRing}`}>
                                    <span className="h-2.5 w-2.5 rounded-full" style={{ background: currentAccount?.color ?? '#5f6368' }} aria-hidden="true" />
                                    <span className="flex-1 truncate text-left">{currentAccount ? currentAccount.name : 'Todas las cuentas'}</span>
                                    <ChevronDown size={16} aria-hidden="true" />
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
                            <NavItem
                                active={route.view === view && !route.folderId}
                                icon={icon}
                                label={label}
                                count={counts[view]}
                                onClick={() => go({ view })}
                            />
                        </li>
                    ))}
                </ul>

                <div className="mt-4 flex items-center justify-between pr-3 pl-6">
                    <h2 className="text-sm font-medium">Etiquetas</h2>
                    <button type="button" aria-label="Crear etiqueta nueva" title="Crear etiqueta nueva" onClick={() => setCreating((c) => !c)} className={`rounded-full p-1.5 hover:bg-black/8 ${focusRing}`}>
                        <Plus size={16} aria-hidden="true" />
                    </button>
                </div>

                {creating && (
                    <form onSubmit={createLabel} className="mx-3 mt-1 mb-2 space-y-2 rounded-lg bg-white p-3 shadow-sm">
                        <label className="block text-xs text-ink-muted">
                            Nombre de la etiqueta
                            <input autoFocus value={name} onChange={(e) => setName(e.target.value)} maxLength={60} className="mt-1 w-full rounded border border-gray-300 px-2 py-1.5 text-sm text-ink outline-none focus:border-accent" />
                        </label>
                        {multi && !route.accountId && (
                            <label className="block text-xs text-ink-muted">
                                Cuenta
                                <select value={labelAccount ?? accounts[0]?.id} onChange={(e) => setLabelAccount(Number(e.target.value))} className="mt-1 w-full rounded border border-gray-300 px-2 py-1.5 text-sm text-ink">
                                    {accounts.map((a) => (
                                        <option key={a.id} value={a.id}>{a.name}</option>
                                    ))}
                                </select>
                            </label>
                        )}
                        <div className="flex justify-end gap-2">
                            <button type="button" onClick={() => setCreating(false)} className="rounded-full px-3 py-1 text-sm hover:bg-black/8">Cancelar</button>
                            <button type="submit" disabled={!name.trim()} className="rounded-full bg-accent px-4 py-1 text-sm text-white disabled:opacity-50">Crear</button>
                        </div>
                    </form>
                )}

                <ul className="pr-3">
                    {labels.length === 0 && !creating && (
                        <li className="flex items-center gap-2 pl-6 text-xs text-ink-muted"><MailQuestion size={14} aria-hidden="true" /> Aún no tienes etiquetas</li>
                    )}
                    {labels.map((f) => {
                        const account = accounts.find((a) => a.id === f.account_id);
                        return (
                            <li key={f.id}>
                                <NavItem
                                    active={route.folderId === f.id}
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
