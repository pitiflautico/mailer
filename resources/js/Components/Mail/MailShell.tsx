import { useEffect, type ReactNode } from 'react';
import { isMockEnabled } from '@/lib/mock/flag';
import { useMail } from '@/store/mail';
import { ComposeDock } from './ComposeWindow';
import { ShortcutsHelp } from './ShortcutsHelp';
import { Sidebar } from './Sidebar';
import { Toasts } from './Toasts';
import { TopBar } from './TopBar';

const FOLDER_POLL_MS = 60_000;

/** App frame shared by the inbox and the settings pages: top bar, sidebar, white card. */
export function MailShell({ children }: { children: ReactNode }) {
    const mock = isMockEnabled();

    useEffect(() => {
        void useMail.getState().bootstrap();
        const timer = setInterval(() => {
            if (document.visibilityState === 'visible') void useMail.getState().refreshFolders();
        }, FOLDER_POLL_MS);
        return () => clearInterval(timer);
    }, []);

    return (
        <div className="flex h-full flex-col bg-surface">
            <a href="#contenido" className="sr-only focus:not-sr-only focus:absolute focus:z-[80] focus:rounded focus:bg-white focus:px-3 focus:py-2">Saltar al contenido</a>
            <TopBar mock={mock} />
            <div className="flex min-h-0 flex-1">
                <Sidebar />
                <main id="contenido" className="min-w-0 flex-1 lg:pr-4 lg:pb-4">
                    <div className="h-full overflow-hidden bg-white lg:rounded-2xl">{children}</div>
                </main>
            </div>
            <ComposeDock />
            <Toasts />
            <ShortcutsHelp />
        </div>
    );
}
