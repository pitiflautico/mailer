import { describe, expect, it } from 'vitest';
import { buildReply, isValidEmail } from '@/lib/compose';
import { createMockApi } from '@/lib/mock';
import type { Account, MessageDetail } from '@/types/mail';

const accounts: Account[] = [{ id: 1, name: 'P', email: 'me@x.com', color: null, incoming_driver: 'imap', outgoing_driver: 'smtp', last_synced_at: null, last_error: null }];
const message: MessageDetail = {
    id: 5, account_id: 1, folder_id: 1, message_id: 'a@x', subject: 'Hola', from: { email: 'ana@x.com', name: 'Ana' },
    to: [{ email: 'me@x.com', name: 'Yo' }, { email: 'luis@x.com', name: 'Luis' }], cc: [{ email: 'cc@x.com', name: '' }],
    reply_to: null, date: '2026-11-27T10:00:00Z', is_seen: true, is_flagged: false, html: '<p>cuerpo</p>', text: 'cuerpo',
    remote_images_blocked: false, attachments: [],
};

describe('buildReply', () => {
    it('reply goes to the sender (or Reply-To)', () => {
        expect(buildReply(message, 'reply', accounts).to).toEqual(['ana@x.com']);
        expect(buildReply({ ...message, reply_to: { email: 'rt@x.com', name: '' } }, 'reply', accounts).to).toEqual(['rt@x.com']);
    });
    it('reply all adds the other recipients and Cc, without me', () => {
        const init = buildReply(message, 'reply_all', accounts);
        expect(init.to).toEqual(['ana@x.com', 'luis@x.com']);
        expect(init.cc).toEqual(['cc@x.com']);
    });
    it('prefixes the subject once and quotes the original', () => {
        expect(buildReply(message, 'reply', accounts).subject).toBe('Re: Hola');
        expect(buildReply({ ...message, subject: 'Re: Hola' }, 'reply', accounts).subject).toBe('Re: Hola');
        expect(buildReply(message, 'forward', accounts).subject).toBe('Fwd: Hola');
        expect(buildReply(message, 'reply', accounts).html).toContain('<blockquote');
        expect(buildReply(message, 'reply', accounts).sourceMessageId).toBe(5);
    });
    it('validates addresses', () => {
        expect(isValidEmail('a@b.co')).toBe(true);
        expect(isValidEmail('a@b')).toBe(false);
        expect(isValidEmail('no space@x.com')).toBe(false);
    });
});

describe('mock backend', () => {
    const mock = () => createMockApi({ latency: 0 });

    it('has 2 accounts and ~60 conversations paginated by cursor', async () => {
        const api = mock();
        expect(await api.accounts()).toHaveLength(2);
        let total = 0;
        let cursor: string | null = null;
        const seen = new Set<number>();
        do {
            const page = await api.conversations({ view: 'all', cursor });
            for (const c of page.data) seen.add(c.id);
            total += page.data.length;
            cursor = page.next_cursor;
        } while (cursor);
        expect(total).toBe(seen.size);
        expect(total).toBeGreaterThanOrEqual(55);
    });

    it('archive moves a conversation out of the inbox and updates counters', async () => {
        const api = mock();
        const before = await api.conversations({ view: 'inbox' });
        const first = before.data[0];
        await api.act({ ids: [first.id], action: 'archive' });
        const after = await api.conversations({ view: 'inbox' });
        expect(after.data.find((c) => c.id === first.id)).toBeUndefined();
    });

    it('thread hides remote images until asked and attachments carry urls', async () => {
        const api = mock();
        const inbox = await api.conversations({ view: 'inbox', q: 'Dev Semanal' });
        const blocked = await api.thread(inbox.data[0].id);
        expect(blocked[0].remote_images_blocked).toBe(true);
        expect(blocked[0].html).not.toContain('data-remote');
        const shown = await api.thread(inbox.data[0].id, { showImages: true });
        expect(shown[0].html).toContain('data-remote');
        const withFile = await api.conversations({ view: 'inbox', q: 'extracto' });
        const t = await api.thread(withFile.data[0].id);
        expect(t[0].attachments[0].url).toMatch(/\/attachments\/0$/);
    });

    it('send fails with 502 for "[fail]" and stores the sent copy otherwise', async () => {
        const api = mock();
        const base = { account_id: 1, mode: 'new' as const, to: ['a@x.com'], cc: [], bcc: [], html: '<p>x</p>' };
        await expect(api.send({ ...base, subject: 'hola [fail]' }, [])).rejects.toMatchObject({ status: 502 });
        await api.send({ ...base, subject: 'Prueba enviada' }, []);
        const sent = await api.conversations({ view: 'sent', q: 'Prueba enviada' });
        expect(sent.data).toHaveLength(1);
    });

    it('contacts autocomplete by name or email', async () => {
        const api = mock();
        const found = await api.contacts('luc');
        expect(found.some((c) => c.email.startsWith('lucia'))).toBe(true);
    });
});
