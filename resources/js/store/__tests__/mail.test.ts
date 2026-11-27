import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { ConversationSummary } from '@/types/mail';

const act = vi.fn();
const folders = vi.fn().mockResolvedValue([]);
const accounts = vi.fn().mockResolvedValue([]);
const sync = vi.fn().mockResolvedValue(undefined);
vi.mock('@/lib/api', () => ({
    ApiError: class ApiError extends Error {},
    api: {
        act: (...a: unknown[]) => act(...a),
        folders: () => folders(),
        accounts: () => accounts(),
        sync: (id: number) => sync(id),
        conversations: () => Promise.resolve({ data: [], next_cursor: null }),
    },
}));

const { useMail } = await import('@/store/mail');
const { useUi } = await import('@/store/ui');

const row = (id: number): ConversationSummary => ({
    id, account_id: 1, folder_id: 1, thread_key: `t${id}`, subject: `S${id}`, snippet: null, participants: [],
    message_count: 1, date: `2026-11-${String(20 - id).padStart(2, '0')}T10:00:00Z`, is_seen: false, is_flagged: false,
    has_attachments: false, labels: [],
});

beforeEach(() => {
    act.mockReset();
    useUi.setState({ toasts: [] });
    useMail.setState({
        list: { key: 'k', items: [row(1), row(2), row(3)], nextCursor: null, status: 'idle', error: null },
        selected: new Set([2]),
        pending: 0,
        folders: [{ id: 1, account_id: 1, path: 'INBOX', name: 'Recibidos', role: 'inbox', total_count: 3, unseen_count: 3 }],
        route: { view: 'inbox', folderId: null, accountId: null, conversationId: null, q: '' },
    });
});

describe('optimistic actions', () => {
    it('applies the change immediately, before the server answers', async () => {
        let resolve!: () => void;
        act.mockReturnValue(new Promise<void>((r) => (resolve = r)));

        const done = useMail.getState().perform({ conversationIds: [2], messageIds: [2], action: 'archive', successText: 'Conversación archivada' });
        expect(useMail.getState().list.items.map((c) => c.id)).toEqual([1, 3]); // already gone
        expect(useMail.getState().selected.size).toBe(0);
        expect(useMail.getState().pending).toBe(1);

        resolve();
        expect(await done).toBe(true);
        expect(act).toHaveBeenCalledWith({ ids: [2], action: 'archive', target_folder_id: undefined });
        expect(useMail.getState().pending).toBe(0);
    });

    it('offers "Deshacer" in the success toast for archive', async () => {
        act.mockResolvedValue(undefined);
        await useMail.getState().perform({ conversationIds: [1], messageIds: [1], action: 'archive', successText: 'Conversación archivada' });
        const toast = useUi.getState().toasts.at(-1)!;
        expect(toast.text).toBe('Conversación archivada');
        expect(toast.action?.label).toBe('Deshacer');
    });

    it('undo moves the conversation back to Recibidos', async () => {
        act.mockResolvedValue(undefined);
        await useMail.getState().perform({ conversationIds: [1], messageIds: [1], action: 'archive', successText: 'Conversación archivada' });
        act.mockClear();
        useUi.getState().toasts.at(-1)!.action!.run();
        await vi.waitFor(() => expect(act).toHaveBeenCalledWith({ ids: [1], action: 'move', target_folder_id: 1 }));
    });

    it('rolls back and shows an error toast when the server fails', async () => {
        act.mockRejectedValue(new Error('IMAP caído'));
        const ok = await useMail.getState().perform({ conversationIds: [2], messageIds: [2], action: 'trash', successText: 'x' });
        expect(ok).toBe(false);
        expect(useMail.getState().list.items.map((c) => c.id)).toEqual([1, 2, 3]); // row is back, in order
        const toast = useUi.getState().toasts.at(-1)!;
        expect(toast.kind).toBe('error');
        expect(toast.text).toContain('IMAP caído');
        expect(useMail.getState().pending).toBe(0);
    });

    it('rolls back flag changes too', async () => {
        act.mockRejectedValue(new Error('boom'));
        await useMail.getState().perform({ conversationIds: [1], messageIds: [1], action: 'star' });
        expect(useMail.getState().list.items[0].is_flagged).toBe(false);
    });
});

describe('bootstrap', () => {
    it('syncs only the accounts that were never synced (first sign-in with a mailbox)', async () => {
        const account = (id: number, last_synced_at: string | null) => ({ id, last_synced_at }) as never;
        accounts.mockResolvedValue([account(1, null), account(2, '2026-11-27T10:00:00Z')]);
        sync.mockClear();

        await useMail.getState().bootstrap();
        await vi.waitFor(() => expect(sync).toHaveBeenCalled());

        expect(sync.mock.calls.map((c) => c[0])).toEqual([1]);
    });
});

describe('background sync', () => {
    it('quiet sync shows no spinner and no error toast', async () => {
        sync.mockReset().mockRejectedValue(new Error('IMAP caído'));
        useMail.setState({ accounts: [{ id: 1, last_synced_at: '2026-11-27T10:00:00Z' } as never], syncing: false });

        const run = useMail.getState().sync(undefined, { quiet: true });
        expect(useMail.getState().syncing).toBe(false);
        await run;

        expect(sync).toHaveBeenCalledWith(1);
        expect(useUi.getState().toasts).toHaveLength(0);
    });

    it('a manual sync while one is running does not start a second one', async () => {
        let release!: () => void;
        sync.mockReset().mockReturnValue(new Promise<void>((r) => (release = r)));
        useMail.setState({ accounts: [{ id: 1, last_synced_at: null } as never], syncing: false });

        const first = useMail.getState().sync(undefined, { quiet: true });
        await useMail.getState().sync();
        release();
        await first;

        expect(sync).toHaveBeenCalledTimes(1);
    });
});
