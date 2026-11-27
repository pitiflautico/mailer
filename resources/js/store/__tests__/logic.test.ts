import { describe, expect, it } from 'vitest';
import { applyActionToItems, applyActionToThread, mergeFirstPage, restoreRows, selectionReducer } from '@/store/logic';
import type { ConversationSummary, Folder, MessageDetail } from '@/types/mail';

const row = (id: number, over: Partial<ConversationSummary> = {}): ConversationSummary => ({
    id, account_id: 1, folder_id: 1, thread_key: `t${id}`, subject: `S${id}`, snippet: null, participants: [],
    message_count: 1, date: `2026-11-${String(30 - id).padStart(2, '0')}T10:00:00Z`, is_seen: false, is_flagged: false,
    has_attachments: false, labels: [], ...over,
});

const folders: Folder[] = [{ id: 9, account_id: 1, path: 'L/Facturas', name: 'Facturas', role: null, total_count: 0, unseen_count: 0 }];
const ctx = { view: 'inbox' as const, folderId: null, folders };

describe('selectionReducer', () => {
    it('toggles, selects all, clears and prunes', () => {
        let s = new Set<number>();
        s = selectionReducer(s, { type: 'toggle', id: 1 });
        s = selectionReducer(s, { type: 'toggle', id: 2 });
        expect([...s]).toEqual([1, 2]);
        s = selectionReducer(s, { type: 'toggle', id: 1 });
        expect([...s]).toEqual([2]);
        s = selectionReducer(s, { type: 'all', ids: [1, 2, 3] });
        expect(s.size).toBe(3);
        s = selectionReducer(s, { type: 'prune', ids: [2, 3] });
        expect([...s].sort()).toEqual([2, 3]);
        expect(selectionReducer(s, { type: 'clear' }).size).toBe(0);
    });

    it('never mutates the previous state', () => {
        const prev = new Set([1]);
        selectionReducer(prev, { type: 'toggle', id: 2 });
        expect([...prev]).toEqual([1]);
    });
});

describe('applyActionToItems', () => {
    const items = [row(1), row(2), row(3)];

    it('removes archived conversations and remembers the originals', () => {
        const r = applyActionToItems(items, [2], 'archive', undefined, ctx);
        expect(r.items.map((c) => c.id)).toEqual([1, 3]);
        expect(r.before.map((c) => c.id)).toEqual([2]);
    });

    it('keeps archived rows in the "all" view', () => {
        const r = applyActionToItems(items, [2], 'archive', undefined, { ...ctx, view: 'all' });
        expect(r.items).toHaveLength(3);
    });

    it('toggles flags in place', () => {
        expect(applyActionToItems(items, [1], 'read', undefined, ctx).items[0].is_seen).toBe(true);
        expect(applyActionToItems(items, [1], 'star', undefined, ctx).items[0].is_flagged).toBe(true);
    });

    it('unstar removes the row in the starred view', () => {
        const r = applyActionToItems([row(1, { is_flagged: true })], [1], 'unstar', undefined, { ...ctx, view: 'starred' });
        expect(r.items).toHaveLength(0);
    });

    it('adds and removes labels', () => {
        const labelled = applyActionToItems(items, [1], 'label', 9, ctx).items[0];
        expect(labelled.labels).toEqual([{ folder_id: 9, name: 'Facturas' }]);
        expect(applyActionToItems([labelled], [1], 'unlabel', 9, ctx).items[0].labels).toEqual([]);
    });

    it('does not touch the input array', () => {
        applyActionToItems(items, [1, 2, 3], 'trash', undefined, ctx);
        expect(items).toHaveLength(3);
    });
});

describe('restoreRows (rollback)', () => {
    it('reinserts removed rows in date order', () => {
        const items = [row(1), row(2), row(3)];
        const { items: after, before } = applyActionToItems(items, [2], 'trash', undefined, ctx);
        expect(restoreRows(after, before).map((c) => c.id)).toEqual([1, 2, 3]);
    });

    it('restores modified rows without clobbering unrelated changes', () => {
        const items = [row(1), row(2)];
        const { items: after, before } = applyActionToItems(items, [1], 'read', undefined, ctx);
        const concurrently = after.map((c) => (c.id === 2 ? { ...c, is_flagged: true } : c));
        const restored = restoreRows(concurrently, before);
        expect(restored[0].is_seen).toBe(false);
        expect(restored[1].is_flagged).toBe(true);
    });
});

describe('applyActionToThread / mergeFirstPage', () => {
    it('patches only the requested messages', () => {
        const msgs = [{ id: 1, is_seen: false, is_flagged: false }, { id: 2, is_seen: false, is_flagged: false }] as MessageDetail[];
        const out = applyActionToThread(msgs, [2], 'read');
        expect(out.map((m) => m.is_seen)).toEqual([false, true]);
    });

    it('merge keeps older loaded pages and drops vanished rows of the first page', () => {
        const current = [row(1), row(2), row(3), row(20), row(21)];
        const firstPage = [row(1), row(3)]; // row 2 disappeared remotely
        const merged = mergeFirstPage(current, firstPage, true);
        expect(merged.map((c) => c.id)).toEqual([1, 3, 20, 21]);
    });

    it('merge replaces everything when there is no next page', () => {
        expect(mergeFirstPage([row(1), row(2)], [row(1)], false).map((c) => c.id)).toEqual([1]);
    });
});
