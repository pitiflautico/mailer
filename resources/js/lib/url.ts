import type { ID, MailView } from '@/types/mail';

/** The part of the UI that lives in the URL: /mail?view=inbox&account=1&c=123 */
export interface MailRoute {
    view: MailView;
    folderId: ID | null; // a user label (overrides view)
    accountId: ID | null; // null => all accounts (unified)
    conversationId: ID | null;
    q: string;
}

export const VIEWS: MailView[] = ['inbox', 'starred', 'unread', 'sent', 'drafts', 'all', 'spam', 'trash'];

export const DEFAULT_ROUTE: MailRoute = { view: 'inbox', folderId: null, accountId: null, conversationId: null, q: '' };

const toId = (value: string | null): ID | null => {
    if (!value) return null;
    const n = Number(value);
    return Number.isInteger(n) && n > 0 ? n : null;
};

export function parseMailUrl(url: string): MailRoute {
    const query = url.includes('?') ? url.slice(url.indexOf('?') + 1).split('#')[0] : '';
    const params = new URLSearchParams(query);
    const view = params.get('view') as MailView | null;
    return {
        view: view && VIEWS.includes(view) ? view : 'inbox',
        folderId: toId(params.get('label')),
        accountId: toId(params.get('account')),
        conversationId: toId(params.get('c')),
        q: params.get('q') ?? '',
    };
}

export function buildMailUrl(route: Partial<MailRoute>): string {
    const r = { ...DEFAULT_ROUTE, ...route };
    const params = new URLSearchParams();
    if (r.folderId) params.set('label', String(r.folderId));
    else if (r.view !== 'inbox') params.set('view', r.view);
    if (r.accountId) params.set('account', String(r.accountId));
    if (r.q) params.set('q', r.q);
    if (r.conversationId) params.set('c', String(r.conversationId));
    const qs = params.toString();
    return qs ? `/mail?${qs}` : '/mail';
}

/** Identity of the list being shown: changes when a new fetch is needed. */
export function listKey(route: MailRoute): string {
    return [route.view, route.folderId ?? '', route.accountId ?? '', route.q].join('|');
}
