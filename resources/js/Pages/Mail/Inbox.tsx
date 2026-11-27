import { Head, Link } from '@inertiajs/react';
import { useEffect } from 'react';
import { ConversationList } from '@/Components/Mail/ConversationList';
import { MailShell } from '@/Components/Mail/MailShell';
import { ThreadView } from '@/Components/Mail/ThreadView';
import { Icon } from '@/Components/Mail/ui';
import { useMailRoute } from '@/lib/nav';
import { runShortcut } from '@/lib/shortcutActions';
import { useShortcuts } from '@/lib/shortcuts';
import { listKey } from '@/lib/url';
import { useMail } from '@/store/mail';

const POLL_MS = 30_000;

const TITLES: Record<string, string> = {
    inbox: 'Recibidos', starred: 'Destacados', unread: 'No leídos', sent: 'Enviados',
    drafts: 'Borradores', all: 'Todos', spam: 'Spam', trash: 'Papelera',
};

function Body() {
    const bootstrapped = useMail((s) => s.bootstrapped);
    const bootError = useMail((s) => s.bootError);
    const accountCount = useMail((s) => s.accounts.length);
    const conversationId = useMail((s) => s.route.conversationId);

    if (bootError) {
        return (
            <div role="alert" className="flex h-full flex-col items-center justify-center gap-3 text-center">
                <Icon name="cloud_off" size={56} className="text-[#c4c7c5]" />
                <p className="text-[#444746]">No se pudo cargar tu correo: {bootError}</p>
                <button type="button" onClick={() => void useMail.getState().bootstrap()} className="rounded-full border border-[#747775] px-5 py-1.5 text-sm font-medium text-accent hover:bg-accent-soft">Reintentar</button>
            </div>
        );
    }
    if (bootstrapped && accountCount === 0) {
        return (
            <div className="flex h-full flex-col items-center justify-center gap-4 p-6 text-center">
                <Icon name="alternate_email" size={64} className="text-[#c4c7c5]" />
                <h1 className="text-[22px]">Conecta tu primera cuenta</h1>
                <p className="max-w-md text-sm text-[#5f6368]">Añade una cuenta de correo (IMAP/SMTP) para ver aquí tus mensajes.</p>
                <Link href="/mail/settings/accounts" className="rounded-full bg-accent px-6 py-2.5 text-sm font-medium text-white hover:bg-[#0a4cb8]">Añadir cuenta</Link>
            </div>
        );
    }
    return conversationId !== null ? <ThreadView /> : <ConversationList />;
}

export default function Inbox() {
    const route = useMailRoute();
    const key = listKey(route);

    // The URL is the source of truth; mirror it into the store before anything loads.
    useEffect(() => {
        useMail.getState().setRoute(route);
    }, [route]);

    useEffect(() => {
        useMail.getState().setRoute(route);
        void useMail.getState().loadList();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key]);

    useEffect(() => {
        if (route.conversationId === null) useMail.getState().closeThread();
        else void useMail.getState().openThread(route.conversationId);
    }, [route.conversationId]);

    // Periodic check for new mail (30 s): an incremental sync with the servers
    // (cheap: by UID), paused while the tab is hidden or an action is in flight.
    useEffect(() => {
        const timer = setInterval(() => {
            const s = useMail.getState();
            if (document.visibilityState === 'visible' && s.pending === 0 && s.list.status === 'idle') void s.sync(undefined, { quiet: true });
        }, POLL_MS);
        return () => clearInterval(timer);
    }, []);

    useShortcuts((command, event) => {
        if (runShortcut(command)) event.preventDefault();
    });

    return (
        <>
            <Head title={route.q ? `Búsqueda: ${route.q}` : (TITLES[route.view] ?? 'Correo')} />
            <MailShell>
                <Body />
            </MailShell>
        </>
    );
}
