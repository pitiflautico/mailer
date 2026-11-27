import { router, usePage } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';
import { goTo } from '@/lib/nav';
import type { MailView } from '@/types/mail';
import { useMail } from '@/store/mail';
import { useUi } from '@/store/ui';
import { Avatar, Icon, IconButton, Menu, MenuItem, focusRing } from './ui';

export const SEARCH_INPUT_ID = 'mail-search';

const SCOPES: { view: MailView; label: string }[] = [
    { view: 'all', label: 'Todos los mensajes' },
    { view: 'inbox', label: 'Recibidos' },
    { view: 'sent', label: 'Enviados' },
    { view: 'starred', label: 'Destacados' },
    { view: 'trash', label: 'Papelera' },
];

export function TopBar({ mock }: { mock: boolean }) {
    const user = (usePage().props.auth as { user?: { name: string; email: string } | null } | undefined)?.user;
    const route = useMail((s) => s.route);
    const toggleSidebar = useUi((s) => s.setSidebarOpen);
    const sidebarOpen = useUi((s) => s.sidebarOpen);
    const setHelp = useUi((s) => s.setHelpOpen);
    const [query, setQuery] = useState(route.q);

    useEffect(() => setQuery(route.q), [route.q]);

    const search = (q: string, view: MailView) => goTo({ q, view, accountId: route.accountId });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const q = query.trim();
        search(q, q && route.view === 'inbox' ? 'all' : route.view);
    };

    const clear = () => {
        setQuery('');
        if (route.q) goTo({ view: route.view, accountId: route.accountId });
        document.getElementById(SEARCH_INPUT_ID)?.focus();
    };

    return (
        <header className="flex h-16 shrink-0 items-center gap-1 px-1 sm:gap-2 sm:px-2">
            <div className="flex items-center gap-0.5 lg:w-64">
                <IconButton icon="menu" label="Menú principal" iconSize={24} aria-expanded={sidebarOpen} className="h-12 w-12" onClick={() => toggleSidebar(!sidebarOpen)} />
                <a href="/mail" aria-label="PiT, ir a Recibidos" className={`ml-1 hidden rounded sm:block ${focusRing}`}>
                    <img src="/brand/logo.svg" alt="PiT" className="h-9 w-auto" />
                </a>
                <a href="/mail" aria-label="PiT, ir a Recibidos" className={`rounded sm:hidden ${focusRing}`}>
                    <img src="/brand/logo-mark.svg" alt="PiT" className="h-8 w-8" />
                </a>
            </div>

            <form role="search" onSubmit={submit} className="group relative ml-1 flex h-12 min-w-0 flex-1 max-w-[720px] items-center rounded-3xl bg-search focus-within:bg-white focus-within:shadow-[0_1px_1px_0_rgba(65,69,73,.3),0_1px_3px_1px_rgba(65,69,73,.15)] sm:ml-6 lg:ml-0">
                <button type="submit" aria-label="Buscar" className={`ml-1 flex h-10 w-10 items-center justify-center rounded-full text-[#444746] hover:bg-black/8 ${focusRing}`}>
                    <Icon name="search" size={24} />
                </button>
                <input
                    id={SEARCH_INPUT_ID}
                    type="text"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder="Buscar en el correo"
                    aria-label="Buscar en el correo"
                    aria-keyshortcuts="/"
                    autoComplete="off"
                    className="h-full min-w-0 flex-1 bg-transparent px-2 text-base outline-none placeholder:text-[#444746]"
                />
                {query && <IconButton icon="close" label="Borrar búsqueda" onClick={clear} />}
                <Menu
                    label="Buscar en"
                    align="right"
                    trigger={({ toggle, open }) => (
                        <IconButton type="button" icon="tune" label="Opciones de búsqueda" aria-haspopup="menu" aria-expanded={open} onClick={toggle} className="mr-1" />
                    )}
                >
                    {(close) => (
                        <>
                            <div className="px-4 pb-1 text-xs text-ink-muted">Buscar en</div>
                            {SCOPES.map((s) => (
                                <MenuItem
                                    key={s.view}
                                    checked={route.view === s.view && !route.folderId}
                                    onClick={() => {
                                        close();
                                        search(query.trim(), s.view);
                                    }}
                                >
                                    {s.label}
                                </MenuItem>
                            ))}
                        </>
                    )}
                </Menu>
            </form>

            <div className="ml-auto flex shrink-0 items-center gap-0.5 pl-2">
                {mock && (
                    <a href="?mock=0" className="mr-2 hidden rounded-full bg-amber-100 px-3 py-1 text-xs font-medium text-amber-900 md:inline" title="Datos de demostración en el navegador. Clic para desactivar.">
                        Modo demo
                    </a>
                )}
                <span className="hidden sm:flex">
                    <IconButton icon="help" label="Atajos de teclado (?)" onClick={() => setHelp(true)} />
                    <IconButton icon="settings" label="Ajustes: gestionar cuentas" onClick={() => router.visit('/mail/settings/accounts')} />
                </span>
                <Menu
                    label="Cuenta"
                    align="right"
                    trigger={({ toggle, open }) => (
                        <button type="button" aria-label={`Cuenta de ${user?.name ?? 'usuario'}`} aria-haspopup="menu" aria-expanded={open} onClick={toggle} className={`ml-1 rounded-full p-1 hover:bg-black/8 ${focusRing}`}>
                            <Avatar name={user?.name ?? '?'} color="#0b57d0" size={32} />
                        </button>
                    )}
                >
                    {(close) => (
                        <>
                            <div className="flex items-center gap-3 border-b border-line px-4 pb-3">
                                <Avatar name={user?.name ?? '?'} color="#0b57d0" size={40} />
                                <div className="min-w-0">
                                    <div className="truncate font-medium">{user?.name}</div>
                                    <div className="truncate text-xs text-ink-muted">{user?.email}</div>
                                </div>
                            </div>
                            <MenuItem
                                onClick={() => {
                                    close();
                                    router.visit('/mail/settings/accounts');
                                }}
                            >
                                Gestionar cuentas
                            </MenuItem>
                            <MenuItem
                                onClick={() => {
                                    close();
                                    router.post('/mail/logout');
                                }}
                            >
                                Cerrar sesión
                            </MenuItem>
                        </>
                    )}
                </Menu>
            </div>
        </header>
    );
}
