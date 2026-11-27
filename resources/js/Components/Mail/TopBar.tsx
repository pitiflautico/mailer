import { router, usePage } from '@inertiajs/react';
import { Mail, Menu as MenuIcon, Search, Settings, LogOut, X } from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { goTo } from '@/lib/nav';
import { useMail } from '@/store/mail';
import { useUi } from '@/store/ui';
import { Avatar, IconButton, Menu, MenuItem } from './ui';

export const SEARCH_INPUT_ID = 'mail-search';

export function TopBar({ mock }: { mock: boolean }) {
    const user = usePage().props.auth?.user as { name: string; email: string } | null | undefined;
    const route = useMail((s) => s.route);
    const toggleSidebar = useUi((s) => s.setSidebarOpen);
    const sidebarOpen = useUi((s) => s.sidebarOpen);
    const [query, setQuery] = useState(route.q);

    useEffect(() => setQuery(route.q), [route.q]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const q = query.trim();
        goTo({ q, view: q && route.view === 'inbox' ? 'all' : route.view, folderId: route.folderId, accountId: route.accountId });
    };

    const clear = () => {
        setQuery('');
        if (route.q) goTo({ view: route.view, accountId: route.accountId });
    };

    return (
        <header className="flex h-16 shrink-0 items-center gap-2 px-2 sm:gap-4 sm:px-4">
            <div className="flex items-center gap-1 sm:w-60">
                <IconButton icon={MenuIcon} label="Menú principal" aria-expanded={sidebarOpen} onClick={() => toggleSidebar(!sidebarOpen)} />
                <a href="/mail" className="hidden items-center gap-2 rounded px-1 text-[22px] text-ink-muted sm:flex focus-visible:outline-2 focus-visible:outline-accent" aria-label="MailCore, ir a Recibidos">
                    <Mail size={26} className="text-accent" aria-hidden="true" />
                    <span>MailCore</span>
                </a>
            </div>

            <form role="search" onSubmit={submit} className="relative flex h-12 max-w-3xl flex-1 items-center rounded-full bg-[#eaf1fb] focus-within:bg-white focus-within:shadow-md">
                <Search size={20} className="ml-4 text-ink-muted" aria-hidden="true" />
                <input
                    id={SEARCH_INPUT_ID}
                    type="search"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder="Buscar en el correo"
                    aria-label="Buscar en el correo"
                    aria-keyshortcuts="/"
                    className="h-full flex-1 bg-transparent px-3 text-base outline-none [&::-webkit-search-cancel-button]:hidden"
                />
                {query && <IconButton icon={X} label="Borrar búsqueda" onClick={clear} className="mr-1" />}
            </form>

            <div className="ml-auto flex items-center gap-2">
                {mock && (
                    <a href="?mock=0" className="hidden rounded-full bg-amber-100 px-3 py-1 text-xs font-medium text-amber-900 md:inline" title="Datos de demostración en el navegador. Clic para desactivar.">
                        Modo demo
                    </a>
                )}
                <Menu
                    label="Cuenta"
                    align="right"
                    trigger={({ toggle, open }) => (
                        <button type="button" aria-label={`Cuenta de ${user?.name ?? 'usuario'}`} aria-haspopup="menu" aria-expanded={open} onClick={toggle} className="rounded-full p-1 hover:bg-black/8 focus-visible:outline-2 focus-visible:outline-accent">
                            <Avatar name={user?.name ?? '?'} color="#0b57d0" size={32} />
                        </button>
                    )}
                >
                    {(close) => (
                        <>
                            <div className="border-b border-gray-200 px-4 pb-2">
                                <div className="font-medium">{user?.name}</div>
                                <div className="text-xs text-ink-muted">{user?.email}</div>
                            </div>
                            <MenuItem
                                onClick={() => {
                                    close();
                                    router.visit('/mail/settings/accounts');
                                }}
                            >
                                <span className="flex items-center gap-2">
                                    <Settings size={16} aria-hidden="true" /> Gestionar cuentas
                                </span>
                            </MenuItem>
                            <MenuItem
                                onClick={() => {
                                    close();
                                    router.post('/mail/logout');
                                }}
                            >
                                <span className="flex items-center gap-2">
                                    <LogOut size={16} aria-hidden="true" /> Cerrar sesión
                                </span>
                            </MenuItem>
                        </>
                    )}
                </Menu>
            </div>
        </header>
    );
}
