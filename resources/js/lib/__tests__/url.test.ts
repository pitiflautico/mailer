import { describe, expect, it } from 'vitest';
import { categorize } from '@/lib/categories';
import { senderLabel } from '@/lib/senders';
import { buildMailUrl, listKey, parseMailUrl } from '@/lib/url';
import type { ConversationSummary } from '@/types/mail';

describe('mail url', () => {
    it('round-trips view, account, label, conversation and search', () => {
        const route = { view: 'starred' as const, folderId: null, accountId: 2, conversationId: 123, q: 'factura' };
        expect(parseMailUrl(buildMailUrl(route))).toEqual(route);
    });

    it('keeps the default inbox url clean', () => {
        expect(buildMailUrl({})).toBe('/mail');
        expect(buildMailUrl({ conversationId: 5 })).toBe('/mail?c=5');
    });

    it('a label overrides the view', () => {
        expect(buildMailUrl({ view: 'sent', folderId: 7 })).toBe('/mail?label=7');
    });

    it('ignores garbage values', () => {
        expect(parseMailUrl('/mail?view=hack&c=abc&account=-1')).toMatchObject({ view: 'inbox', conversationId: null, accountId: null });
    });

    it('listKey ignores the open conversation', () => {
        const a = parseMailUrl('/mail?view=sent');
        const b = parseMailUrl('/mail?view=sent&c=9');
        expect(listKey(a)).toBe(listKey(b));
    });
});

const conv = (email: string, subject: string): ConversationSummary => ({
    id: 1, account_id: 1, folder_id: 1, thread_key: 'k', subject, snippet: null,
    participants: [{ email, name: '' }], message_count: 1, date: null, is_seen: true, is_flagged: false, has_attachments: false, labels: [],
});

describe('categorize (client heuristic)', () => {
    it('puts newsletters and offers in Promociones', () => {
        expect(categorize(conv('news@tienda.example', 'Hola'))).toBe('promotions');
        expect(categorize(conv('ana@x.example', '-20% en cafés'))).toBe('promotions');
    });
    it('puts social/notification senders in Social', () => {
        expect(categorize(conv('notifications@github.com', 'PR'))).toBe('social');
    });
    it('defaults to Principal', () => {
        expect(categorize(conv('lucia@gmail.example', 'Cena del viernes'))).toBe('primary');
    });
});

describe('senderLabel', () => {
    const own = ['me@x.com'];
    it('shows the full name for a single sender', () => {
        expect(senderLabel([{ email: 'a@x.com', name: 'Ana Beltrán' }], own)).toBe('Ana Beltrán');
    });
    it('uses first names, "yo" and ellipsis for long threads', () => {
        expect(senderLabel([{ email: 'a@x.com', name: 'Ana B' }, { email: 'me@x.com', name: 'Dani' }], own)).toBe('Ana, yo');
        const many = ['A', 'B', 'C', 'D'].map((n) => ({ email: `${n}@x.com`, name: n }));
        expect(senderLabel(many, own)).toBe('A, ..., D');
    });
});
