import { router, usePage } from '@inertiajs/react';
import { useMemo } from 'react';
import { buildMailUrl, parseMailUrl, type MailRoute } from '@/lib/url';
import { useMail } from '@/store/mail';

/** The route currently in the URL (the URL is the source of truth for view / folder / open conversation). */
export function useMailRoute(): MailRoute {
    const { url } = usePage();
    return useMemo(() => parseMailUrl(url), [url]);
}

// True while the open conversation was reached by a push from the list, so "back" can use history.
let openedByPush = false;

const onInbox = () => window.location.pathname.replace(/\/+$/, '') === '/mail';

export function navigate(partial: Partial<MailRoute>, options: { replace?: boolean } = {}): void {
    const current = useMail.getState().route;
    const url = buildMailUrl({ ...current, ...partial });
    // From other pages (settings) a full Inertia visit loads the inbox; inside the inbox it is a client-side push.
    if (!onInbox()) {
        router.visit(url);
        return;
    }
    const visit = { url, preserveState: true, preserveScroll: true };
    if (options.replace) router.replace(visit);
    else router.push(visit);
}

export function openConversation(id: number): void {
    openedByPush = true;
    navigate({ conversationId: id });
}

export function closeConversation(): void {
    if (openedByPush) {
        openedByPush = false;
        window.history.back();
    } else {
        navigate({ conversationId: null }, { replace: true });
    }
}

/** Switch view/label/account: always closes the open conversation and the search. */
export function goTo(partial: Partial<MailRoute>): void {
    openedByPush = false;
    navigate({ conversationId: null, q: '', folderId: null, ...partial });
}
