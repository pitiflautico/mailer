import { create } from 'zustand';
import { api, ApiError } from '@/lib/api';
import { DEFAULT_ROUTE, listKey, type MailRoute } from '@/lib/url';
import type { Account, ConversationSummary, Folder, ID, MessageAction, MessageDetail } from '@/types/mail';
import {
    applyActionToItems,
    applyActionToThread,
    mergeFirstPage,
    restoreRows,
    selectionReducer,
    type SelectionAction,
} from './logic';
import { useUi } from './ui';

type Status = 'idle' | 'loading' | 'loadingMore' | 'error';

interface ListState {
    key: string;
    items: ConversationSummary[];
    nextCursor: string | null;
    status: Status;
    error: string | null;
}

interface ThreadState {
    id: ID | null;
    messages: MessageDetail[];
    status: 'idle' | 'loading' | 'error';
    error: string | null;
    showImages: boolean;
}

export interface PerformOptions {
    /** Rows of the list affected (their ids are the latest message id of each conversation). */
    conversationIds: ID[];
    /** Message ids sent to the server. For list rows this is the conversation ids. */
    messageIds: ID[];
    action: MessageAction;
    targetFolderId?: ID;
    /** Toast text on success (with Undo when the action can be reverted). */
    successText?: string;
}

interface MailState {
    accounts: Account[];
    folders: Folder[];
    bootstrapped: boolean;
    bootError: string | null;
    route: MailRoute;
    list: ListState;
    selected: Set<ID>;
    cursorId: ID | null; // keyboard cursor (j/k)
    thread: ThreadState;
    pending: number; // in-flight optimistic actions
    syncing: boolean;

    setRoute: (route: MailRoute) => void;
    bootstrap: () => Promise<void>;
    refreshFolders: () => Promise<void>;
    loadList: (options?: { silent?: boolean }) => Promise<void>;
    loadMore: () => Promise<void>;
    openThread: (id: ID, options?: { showImages?: boolean }) => Promise<void>;
    closeThread: () => void;
    select: (action: SelectionAction) => void;
    setCursor: (id: ID | null) => void;
    perform: (options: PerformOptions) => Promise<boolean>;
    /** Syncs the given accounts, or those of the current route when omitted. */
    sync: (only?: Account[], options?: { quiet?: boolean }) => Promise<void>;
}

const emptyList = (key = ''): ListState => ({ key, items: [], nextCursor: null, status: 'idle', error: null });
const emptyThread = (): ThreadState => ({ id: null, messages: [], status: 'idle', error: null, showImages: false });

export const errorMessage = (e: unknown): string => (e instanceof ApiError || e instanceof Error ? e.message : 'Ha ocurrido un error.');

let listRequest = 0;
let threadRequest = 0;

const SUCCESS_TEXT: Partial<Record<MessageAction, [string, string]>> = {
    archive: ['Conversación archivada', 'conversaciones archivadas'],
    trash: ['Conversación movida a la papelera', 'conversaciones movidas a la papelera'],
    spam: ['Conversación marcada como spam', 'conversaciones marcadas como spam'],
    not_spam: ['Conversación movida a Recibidos', 'conversaciones movidas a Recibidos'],
    delete_forever: ['Conversación eliminada definitivamente', 'conversaciones eliminadas definitivamente'],
};

export function successText(action: MessageAction, count: number): string | undefined {
    const pair = SUCCESS_TEXT[action];
    if (!pair) return undefined;
    return count === 1 ? pair[0] : `${count} ${pair[1]}`;
}

/** One sync at a time, whether started by the user, the poll or a send. */
let syncInFlight = false;

export const useMail = create<MailState>()((set, get) => ({
    accounts: [],
    folders: [],
    bootstrapped: false,
    bootError: null,
    route: DEFAULT_ROUTE,
    list: emptyList(),
    selected: new Set(),
    cursorId: null,
    thread: emptyThread(),
    pending: 0,
    syncing: false,

    setRoute: (route) => set({ route }),

    bootstrap: async () => {
        try {
            const [accounts, folders] = await Promise.all([api.accounts(), api.folders()]);
            set({ accounts, folders, bootstrapped: true, bootError: null });
            // A just-connected account (first sign-in with a mailbox, or one an admin
            // just added) has no cache yet: fetch it now instead of waiting for cron.
            const neverSynced = accounts.filter((a) => a.last_synced_at === null);
            if (neverSynced.length > 0) void get().sync(neverSynced);
        } catch (e) {
            set({ bootstrapped: true, bootError: errorMessage(e) });
        }
    },

    refreshFolders: async () => {
        try {
            const [folders, accounts] = await Promise.all([api.folders(), api.accounts()]);
            set({ folders, accounts });
        } catch {
            // counters are cosmetic; the next poll retries
        }
    },

    loadList: async ({ silent = false } = {}) => {
        const { route } = get();
        const key = listKey(route);
        const request = ++listRequest;
        const query = { view: route.view, folder_id: route.folderId, account_id: route.accountId, q: route.q };
        if (!silent) set({ list: { ...emptyList(key), status: 'loading' }, selected: new Set(), cursorId: null });
        try {
            const page = await api.conversations(query);
            if (request !== listRequest) return;
            set((s) => {
                const items = silent ? mergeFirstPage(s.list.items, page.data, page.next_cursor !== null) : page.data;
                return {
                    list: {
                        key,
                        items,
                        nextCursor: silent && s.list.items.length > page.data.length ? s.list.nextCursor : page.next_cursor,
                        status: 'idle',
                        error: null,
                    },
                    selected: selectionReducer(s.selected, { type: 'prune', ids: items.map((c) => c.id) }),
                };
            });
        } catch (e) {
            if (request !== listRequest) return;
            if (silent) return; // keep what is on screen; try again next tick
            set((s) => ({ list: { ...s.list, status: 'error', error: errorMessage(e) } }));
        }
    },

    loadMore: async () => {
        const { list, route } = get();
        if (!list.nextCursor || list.status !== 'idle') return;
        const request = ++listRequest;
        const key = list.key;
        set({ list: { ...list, status: 'loadingMore' } });
        try {
            const page = await api.conversations({
                view: route.view,
                folder_id: route.folderId,
                account_id: route.accountId,
                q: route.q,
                cursor: list.nextCursor,
            });
            if (request !== listRequest || get().list.key !== key) return;
            set((s) => {
                const known = new Set(s.list.items.map((c) => c.id));
                return {
                    list: {
                        ...s.list,
                        items: [...s.list.items, ...page.data.filter((c) => !known.has(c.id))],
                        nextCursor: page.next_cursor,
                        status: 'idle',
                    },
                };
            });
        } catch (e) {
            if (request !== listRequest) return;
            set((s) => ({ list: { ...s.list, status: 'idle' } }));
            useUi.getState().toast(`No se pudo cargar más: ${errorMessage(e)}`, { kind: 'error' });
        }
    },

    openThread: async (id, options = {}) => {
        const request = ++threadRequest;
        const showImages = options.showImages ?? false;
        const keep = get().thread.id === id;
        set((s) => ({
            thread: { id, messages: keep ? s.thread.messages : [], status: keep ? 'idle' : 'loading', error: null, showImages },
        }));
        try {
            const messages = await api.thread(id, { showImages });
            if (request !== threadRequest) return;
            set({ thread: { id, messages, status: 'idle', error: null, showImages } });
            const unseen = messages.filter((m) => !m.is_seen).map((m) => m.id);
            if (unseen.length > 0) {
                void get().perform({ conversationIds: [id], messageIds: unseen, action: 'read' });
            }
        } catch (e) {
            if (request !== threadRequest) return;
            set((s) => ({ thread: { ...s.thread, status: 'error', error: errorMessage(e) } }));
        }
    },

    closeThread: () => {
        threadRequest++;
        set({ thread: emptyThread() });
    },

    select: (action) => set((s) => ({ selected: selectionReducer(s.selected, action) })),
    setCursor: (id) => set({ cursorId: id }),

    perform: async ({ conversationIds, messageIds, action, targetFolderId, successText: text }) => {
        const state = get();
        const ctx = { view: state.route.view, folderId: state.route.folderId, folders: state.folders };
        const optimistic = applyActionToItems(state.list.items, conversationIds, action, targetFolderId, ctx);
        const threadBefore = state.thread.messages;

        set((s) => ({
            list: { ...s.list, items: optimistic.items },
            thread: { ...s.thread, messages: applyActionToThread(s.thread.messages, messageIds, action) },
            selected: selectionReducer(s.selected, { type: 'prune', ids: optimistic.items.map((c) => c.id) }),
            cursorId: s.cursorId !== null && optimistic.items.some((c) => c.id === s.cursorId) ? s.cursorId : null,
            pending: s.pending + 1,
        }));

        try {
            await api.act({ ids: messageIds, action, target_folder_id: targetFolderId });
            void get().refreshFolders();
            if (text) {
                const undo = buildUndo(action, optimistic.before, state.folders);
                useUi.getState().toast(text, undo ? { action: { label: 'Deshacer', run: undo } } : undefined);
            }
            return true;
        } catch (e) {
            set((s) => ({
                list: { ...s.list, items: restoreRows(s.list.items, optimistic.before) },
                thread: s.thread.id === state.thread.id && s.thread.id !== null ? { ...s.thread, messages: threadBefore } : s.thread,
            }));
            useUi.getState().toast(`No se pudo completar la acción: ${errorMessage(e)}`, { kind: 'error' });
            return false;
        } finally {
            set((s) => ({ pending: s.pending - 1 }));
        }
    },

    // quiet: background sync (poll, after sending): no spinner and no error toast;
    // a failing account shows its error in Settings and the next poll retries.
    sync: async (only, options) => {
        const quiet = options?.quiet ?? false;
        const { accounts, route } = get();
        if (get().syncing || syncInFlight) return;
        syncInFlight = true;
        if (!quiet) set({ syncing: true });
        const targets = only ?? (route.accountId ? accounts.filter((a) => a.id === route.accountId) : accounts);
        try {
            const results = await Promise.allSettled(targets.map((a) => api.sync(a.id)));
            const failed = results.find((r): r is PromiseRejectedResult => r.status === 'rejected');
            if (failed && !quiet) useUi.getState().toast(`Error al sincronizar: ${errorMessage(failed.reason)}`, { kind: 'error' });
            await Promise.all([get().loadList({ silent: true }), get().refreshFolders()]);
        } finally {
            syncInFlight = false;
            if (!quiet) set({ syncing: false });
        }
    },
}));

/** Reverse of archive/trash/spam: move the conversations back to Recibidos. */
function buildUndo(action: MessageAction, rows: ConversationSummary[], folders: Folder[]): (() => void) | null {
    if (!['archive', 'trash', 'spam', 'not_spam'].includes(action) || rows.length === 0) return null;
    return () => {
        const byAccount = new Map<ID, ID[]>();
        for (const row of rows) byAccount.set(row.account_id, [...(byAccount.get(row.account_id) ?? []), ...(row.message_ids ?? [row.id])]);
        void (async () => {
            try {
                await Promise.all(
                    [...byAccount].map(([accountId, ids]) => {
                        if (action === 'not_spam') return api.act({ ids, action: 'spam' });
                        const inbox = folders.find((f) => f.account_id === accountId && f.role === 'inbox');
                        if (!inbox) throw new Error('No se encontró la carpeta Recibidos.');
                        return api.act({ ids, action: 'move', target_folder_id: inbox.id });
                    }),
                );
                await Promise.all([useMail.getState().loadList({ silent: true }), useMail.getState().refreshFolders()]);
            } catch (e) {
                useUi.getState().toast(`No se pudo deshacer: ${errorMessage(e)}`, { kind: 'error' });
            }
        })();
    };
}
