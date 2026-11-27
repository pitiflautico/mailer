import type { ConversationSummary, Folder, ID, MailView, MessageAction, MessageDetail } from '@/types/mail';

/* ---------------------------------------------------------------- selection */

export type SelectionAction =
    | { type: 'toggle'; id: ID }
    | { type: 'set'; id: ID; selected: boolean }
    | { type: 'all'; ids: ID[] }
    | { type: 'clear' }
    | { type: 'prune'; ids: ID[] }; // keep only ids that still exist

/** Pure reducer for the set of selected conversation ids. */
export function selectionReducer(state: ReadonlySet<ID>, action: SelectionAction): Set<ID> {
    const next = new Set(state);
    switch (action.type) {
        case 'toggle':
            if (next.has(action.id)) next.delete(action.id);
            else next.add(action.id);
            return next;
        case 'set':
            if (action.selected) next.add(action.id);
            else next.delete(action.id);
            return next;
        case 'all':
            return new Set(action.ids);
        case 'clear':
            return new Set();
        case 'prune': {
            const keep = new Set(action.ids);
            return new Set([...next].filter((id) => keep.has(id)));
        }
    }
}

/* ------------------------------------------------------ optimistic updates */

export interface ListContext {
    view: MailView;
    folderId: ID | null;
    folders: Folder[];
}

/** Does this action make the conversation disappear from the list being shown? */
export function removesFromList(action: MessageAction, targetFolderId: ID | undefined, ctx: ListContext): boolean {
    switch (action) {
        case 'trash':
        case 'spam':
        case 'delete_forever':
        case 'move':
            return true;
        case 'archive':
            return !(ctx.view === 'all' || ctx.view === 'starred' || ctx.folderId !== null);
        case 'not_spam':
            return ctx.view === 'spam';
        case 'unstar':
            return ctx.view === 'starred';
        case 'unlabel':
            return ctx.folderId !== null && ctx.folderId === targetFolderId;
        default:
            return false;
    }
}

function patchConversation(c: ConversationSummary, action: MessageAction, targetFolderId: ID | undefined, ctx: ListContext): ConversationSummary {
    switch (action) {
        case 'read':
            return { ...c, is_seen: true };
        case 'unread':
            return { ...c, is_seen: false };
        case 'star':
            return { ...c, is_flagged: true };
        case 'unstar':
            return { ...c, is_flagged: false };
        case 'label': {
            const folder = ctx.folders.find((f) => f.id === targetFolderId);
            if (!folder || c.labels.some((l) => l.folder_id === folder.id)) return c;
            return { ...c, labels: [...c.labels, { folder_id: folder.id, name: folder.name }] };
        }
        case 'unlabel':
            return { ...c, labels: c.labels.filter((l) => l.folder_id !== targetFolderId) };
        default:
            return c;
    }
}

export interface OptimisticResult {
    items: ConversationSummary[];
    /** Rows as they were before the change; feed them to `restoreRows` to roll back. */
    before: ConversationSummary[];
}

/** Apply an action to the given conversations of a list. Pure: returns new items + what is needed to undo. */
export function applyActionToItems(
    items: ConversationSummary[],
    conversationIds: ID[],
    action: MessageAction,
    targetFolderId: ID | undefined,
    ctx: ListContext,
): OptimisticResult {
    const ids = new Set(conversationIds);
    const before = items.filter((c) => ids.has(c.id));
    const remove = removesFromList(action, targetFolderId, ctx);
    const next: ConversationSummary[] = [];
    for (const c of items) {
        if (!ids.has(c.id)) next.push(c);
        else if (!remove) next.push(patchConversation(c, action, targetFolderId, ctx));
    }
    return { items: next, before };
}

const byDateDesc = (a: ConversationSummary, b: ConversationSummary) => (b.date ?? '').localeCompare(a.date ?? '');

/**
 * Roll back: put the saved rows back (replacing modified ones, re-inserting removed ones in date order).
 * Other rows are left alone, so concurrent changes are not clobbered.
 */
export function restoreRows(items: ConversationSummary[], rows: ConversationSummary[]): ConversationSummary[] {
    const saved = new Map(rows.map((r) => [r.id, r]));
    const seen = new Set<ID>();
    const out = items.map((c) => {
        const original = saved.get(c.id);
        if (original) {
            seen.add(c.id);
            return original;
        }
        return c;
    });
    const missing = rows.filter((r) => !seen.has(r.id));
    return missing.length ? [...out, ...missing].sort(byDateDesc) : out;
}

/** Same optimistic patch for the messages of the open thread. */
export function applyActionToThread(messages: MessageDetail[], messageIds: ID[], action: MessageAction): MessageDetail[] {
    const ids = new Set(messageIds);
    return messages.map((m) => {
        if (!ids.has(m.id)) return m;
        switch (action) {
            case 'read':
                return { ...m, is_seen: true };
            case 'unread':
                return { ...m, is_seen: false };
            case 'star':
                return { ...m, is_flagged: true };
            case 'unstar':
                return { ...m, is_flagged: false };
            default:
                return m;
        }
    });
}

/**
 * Merge a freshly fetched first page into the current list (periodic refresh):
 * keeps rows already loaded beyond the first page, but drops the ones the server no longer returns within it.
 */
export function mergeFirstPage(current: ConversationSummary[], firstPage: ConversationSummary[], hasMore: boolean): ConversationSummary[] {
    if (!hasMore || firstPage.length === 0) return firstPage;
    const oldest = firstPage[firstPage.length - 1].date ?? '';
    const ids = new Set(firstPage.map((c) => c.id));
    const tail = current.filter((c) => !ids.has(c.id) && (c.date ?? '') < oldest);
    return [...firstPage, ...tail];
}

/** Unread count of the inbox / spam for the sidebar. */
export function unseenByRole(folders: Folder[], role: string, accountId: ID | null): number {
    return folders
        .filter((f) => f.role === role && (accountId === null || f.account_id === accountId))
        .reduce((sum, f) => sum + f.unseen_count, 0);
}
