import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError, attachmentUrl, buildComposeForm, httpApi } from '@/lib/api';

const fetchMock = vi.fn();

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

beforeEach(() => {
    document.head.innerHTML = '<meta name="csrf-token" content="tok-123">';
    fetchMock.mockReset();
    vi.stubGlobal('fetch', fetchMock);
});
afterEach(() => vi.unstubAllGlobals());

describe('http api client', () => {
    it('sends the CSRF token and JSON headers', async () => {
        fetchMock.mockResolvedValue(json([]));
        await httpApi.accounts();
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/mail/api/accounts');
        expect(init.headers['X-CSRF-TOKEN']).toBe('tok-123');
        expect(init.headers.Accept).toBe('application/json');
        expect(init.credentials).toBe('same-origin');
    });

    it('prefers the fresh XSRF-TOKEN cookie over a stale meta tag (session regenerated at login)', async () => {
        document.cookie = 'XSRF-TOKEN=fresh%3D%3D; path=/';
        fetchMock.mockResolvedValue(json([]));
        await httpApi.accounts();
        const init = fetchMock.mock.calls[0][1];
        expect(init.headers['X-XSRF-TOKEN']).toBe('fresh==');
        expect(init.headers['X-CSRF-TOKEN']).toBeUndefined();
        document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
    });

    it('builds the conversations query and skips empty params', async () => {
        fetchMock.mockResolvedValue(json({ data: [], next_cursor: null }));
        await httpApi.conversations({ view: 'inbox', account_id: 2, q: '', cursor: 'abc' });
        expect(fetchMock.mock.calls[0][0]).toBe('/mail/api/conversations?view=inbox&account_id=2&cursor=abc');
    });

    it('posts actions as JSON', async () => {
        fetchMock.mockResolvedValue(new Response(null, { status: 204 }));
        await httpApi.act({ ids: [1, 2], action: 'move', target_folder_id: 5 });
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/mail/api/messages/actions');
        expect(init.method).toBe('POST');
        expect(init.headers['Content-Type']).toBe('application/json');
        expect(JSON.parse(init.body)).toEqual({ ids: [1, 2], action: 'move', target_folder_id: 5 });
    });

    it('turns 422 into an ApiError with the first validation message', async () => {
        fetchMock.mockResolvedValue(json({ message: 'The given data was invalid.', errors: { to: ['Indica al menos un destinatario.'] } }, 422));
        const error = await httpApi.send({ account_id: 1, mode: 'new', to: [], cc: [], bcc: [], subject: '', html: '' }, []).catch((e) => e);
        expect(error).toBeInstanceOf(ApiError);
        expect(error.status).toBe(422);
        expect(error.message).toBe('Indica al menos un destinatario.');
        expect(error.errors.to).toHaveLength(1);
    });

    it('turns 502 into a readable message', async () => {
        fetchMock.mockResolvedValue(json({}, 502));
        const error = await httpApi.folders().catch((e) => e);
        expect(error.status).toBe(502);
        expect(error.message).toMatch(/servidor de correo/);
    });

    it('keeps the server message on 502 when there is one', async () => {
        fetchMock.mockResolvedValue(json({ message: 'Autenticación IMAP fallida' }, 502));
        const error = await httpApi.folders().catch((e) => e);
        expect(error.message).toBe('Autenticación IMAP fallida');
    });

    it('handles expired sessions (419) and network failures', async () => {
        fetchMock.mockResolvedValue(json({}, 419));
        expect((await httpApi.folders().catch((e) => e)).message).toMatch(/caducado/);
        fetchMock.mockRejectedValue(new TypeError('Failed to fetch'));
        const offline = await httpApi.folders().catch((e) => e);
        expect(offline.status).toBe(0);
    });

    it('sends mail as multipart with array fields and files', async () => {
        fetchMock.mockResolvedValue(json({ ok: true }));
        const file = new File(['hola'], 'nota.txt', { type: 'text/plain' });
        await httpApi.send({ account_id: 3, mode: 'reply', source_message_id: 9, to: ['a@x.com', 'b@x.com'], cc: [], bcc: ['c@x.com'], subject: 'Re: Hola', html: '<p>ok</p>' }, [file]);
        const [url, init] = fetchMock.mock.calls[0];
        expect(url).toBe('/mail/api/send');
        expect(init.body).toBeInstanceOf(FormData);
        expect(init.headers['Content-Type']).toBeUndefined(); // the browser adds the boundary
        const form = init.body as FormData;
        expect(form.getAll('to[]')).toEqual(['a@x.com', 'b@x.com']);
        expect(form.getAll('bcc[]')).toEqual(['c@x.com']);
        expect(form.get('source_message_id')).toBe('9');
        expect((form.getAll('attachments[]')[0] as File).name).toBe('nota.txt');
    });

    it('exposes attachment urls and unwraps {data: []} lists', async () => {
        expect(attachmentUrl(7, 2)).toBe('/mail/api/messages/7/attachments/2');
        fetchMock.mockResolvedValue(json({ data: [{ id: 1 }] }));
        expect(await httpApi.accounts()).toEqual([{ id: 1 }]);
        expect(buildComposeForm({ account_id: 1, mode: 'new', to: [], cc: [], bcc: [], subject: 's', html: '' }, []).get('draft_id')).toBeNull();
    });
});
