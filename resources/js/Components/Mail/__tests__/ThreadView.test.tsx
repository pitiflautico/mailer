import { render, screen, within } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { MessageDetail } from '@/types/mail';

vi.mock('@inertiajs/react', () => ({ router: { push: vi.fn(), replace: vi.fn(), visit: vi.fn(), post: vi.fn() }, usePage: () => ({ url: '/mail?c=1', props: {} }) }));

const { ThreadView } = await import('@/Components/Mail/ThreadView');
const { MessageFrame, buildSrcDoc, FRAME_SANDBOX } = await import('@/Components/Mail/MessageFrame');
const { useMail } = await import('@/store/mail');

const msg = (id: number, over: Partial<MessageDetail> = {}): MessageDetail => ({
    id, account_id: 1, folder_id: 1, message_id: `${id}@x`, subject: 'Asunto', from: { email: 'ana@x.com', name: 'Ana' },
    to: [{ email: 'me@x.com', name: 'Yo' }], cc: [], reply_to: null, date: '2026-11-27T10:00:00Z', is_seen: true, is_flagged: false,
    html: `<p>Hola ${id}</p><script>alert(1)</script>`, text: `Hola ${id}`, remote_images_blocked: false, attachments: [], ...over,
});

beforeEach(() => {
    useMail.setState({
        accounts: [{ id: 1, name: 'P', email: 'me@x.com', color: null, incoming_driver: 'imap', outgoing_driver: 'smtp', last_synced_at: null, last_error: null }],
        thread: { id: 3, status: 'idle', error: null, showImages: false, messages: [msg(1), msg(2), msg(3, { is_seen: false, remote_images_blocked: true, attachments: [{ index: 0, filename: 'a.pdf', content_type: 'application/pdf', size: 2048, inline: false, url: '/mail/api/messages/3/attachments/0' }] })] },
    });
});

describe('thread rendering', () => {
    it('renders message bodies in sandboxed iframes WITHOUT allow-scripts', () => {
        render(<ThreadView />);
        const frames = document.querySelectorAll('iframe');
        expect(frames.length).toBeGreaterThan(0);
        for (const frame of frames) {
            const sandbox = frame.getAttribute('sandbox') ?? '';
            expect(frame).toHaveAttribute('sandbox');
            expect(sandbox.split(/\s+/)).not.toContain('allow-scripts');
            expect(frame.getAttribute('srcdoc')).toContain('Content-Security-Policy');
        }
    });

    it('never allows scripts, with or without remote images', () => {
        expect(FRAME_SANDBOX.split(' ')).not.toContain('allow-scripts');
        expect(buildSrcDoc('<p>x</p>', null, false)).toContain("img-src data:;");
        expect(buildSrcDoc('<p>x</p>', null, true)).toContain('img-src data: http: https:');
        expect(buildSrcDoc('<p>x</p>', null, true)).not.toContain('script-src');
    });

    it('renders plain text safely escaped when there is no html', () => {
        render(<MessageFrame html={null} text={'<img src=x onerror=alert(1)>'} allowRemoteImages={false} title="t" />);
        const doc = document.querySelector('iframe')!.getAttribute('srcdoc')!;
        expect(doc).toContain('&lt;img src=x');
        expect(doc).not.toContain('<img src=x');
    });

    it('folds read messages and expands the last/unread ones', () => {
        render(<ThreadView />);
        // messages 1 and 2 are read and not last: only the collapsed summary buttons exist for them
        expect(screen.getAllByRole('article', { name: /plegado/ })).toHaveLength(2);
        expect(document.querySelectorAll('iframe')).toHaveLength(1);
    });

    it('shows the hidden-images notice with the action and the attachment card', () => {
        render(<ThreadView />);
        expect(screen.getByText(/Las imágenes están ocultas/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Mostrar imágenes' })).toBeInTheDocument();
        const card = screen.getByRole('link', { name: /a\.pdf/ });
        expect(card).toHaveAttribute('href', '/mail/api/messages/3/attachments/0');
        expect(within(card).getByText('2 KB')).toBeInTheDocument();
    });

    it('offers Responder / Responder a todos / Reenviar at the end', () => {
        render(<ThreadView />);
        for (const name of ['Responder', 'Responder a todos', 'Reenviar']) {
            expect(screen.getAllByRole('button', { name: new RegExp(`^${name}$`) }).length).toBeGreaterThan(0);
        }
    });
});
