import type {
    Account,
    ActionRequest,
    Folder,
    ID,
    MailAddress,
    MailView,
    MessageDetail,
    Paginated,
    ConversationSummary,
    ProviderPreset,
    SendRequest,
} from '@/types/mail';
import { isMockEnabled } from '@/lib/mock/flag';

/** Error raised for any non-2xx answer. `errors` carries Laravel's 422 field bag. */
export class ApiError extends Error {
    constructor(
        public status: number,
        message: string,
        public errors: Record<string, string[]> = {},
    ) {
        super(message);
        this.name = 'ApiError';
    }
}

export interface ConversationQuery {
    view?: MailView;
    folder_id?: ID | null;
    account_id?: ID | null;
    q?: string;
    cursor?: string | null;
}

export interface ThreadOptions {
    /** Ask the server to keep remote images (the "Mostrar imágenes" button). */
    showImages?: boolean;
}

/** Fields of a draft/send request that are not files. */
export type ComposePayload = Omit<SendRequest, 'draft_id'> & { draft_id?: ID };

/** Free-form body for the account endpoints owned by Settings/Accounts. */
export type AccountInput = Record<string, unknown>;

/** The whole /mail/api surface. Implemented over HTTP and by the in-browser mock. */
export interface MailApi {
    accounts(): Promise<Account[]>;
    providers(): Promise<ProviderPreset[]>;
    testAccount(input: AccountInput): Promise<{ incoming: boolean; outgoing: boolean; message?: string }>;
    createAccount(input: AccountInput): Promise<Account>;
    updateAccount(id: ID, input: AccountInput): Promise<Account>;
    deleteAccount(id: ID): Promise<void>;
    sync(accountId: ID): Promise<void>;

    folders(): Promise<Folder[]>;
    conversations(query: ConversationQuery): Promise<Paginated<ConversationSummary>>;
    thread(messageId: ID, options?: ThreadOptions): Promise<MessageDetail[]>;

    act(request: ActionRequest): Promise<void>;
    createLabel(accountId: ID, name: string): Promise<Folder>;
    renameLabel(folderId: ID, name: string): Promise<Folder>;
    deleteLabel(folderId: ID): Promise<void>;

    send(payload: ComposePayload, attachments: File[]): Promise<void>;
    saveDraft(payload: ComposePayload, attachments: File[]): Promise<{ id: ID | null }>;
    deleteDraft(id: ID): Promise<void>;
    contacts(q: string): Promise<MailAddress[]>;
}

const BASE = '/mail/api';

export function attachmentUrl(messageId: ID, index: number): string {
    return `${BASE}/messages/${messageId}/attachments/${index}`;
}

/**
 * CSRF header for the current session. Laravel refreshes the XSRF-TOKEN cookie
 * on every response, while the <meta> tag is only rendered on the first full
 * page load and goes stale when login regenerates the session (Inertia does
 * not reload the blade). Prefer the cookie; fall back to the meta tag.
 */
export function csrfHeaders(): Record<string, string> {
    const cookie = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));
    if (cookie) return { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) };
    return { 'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '' };
}

function firstError(errors: Record<string, string[]>): string | null {
    for (const messages of Object.values(errors)) {
        if (messages?.[0]) return messages[0];
    }
    return null;
}

async function toApiError(response: Response): Promise<ApiError> {
    let body: { message?: string; errors?: Record<string, string[]> } = {};
    try {
        body = await response.json();
    } catch {
        // non-JSON error page
    }
    const errors = body.errors ?? {};
    let message = firstError(errors) ?? body.message ?? '';
    if (response.status === 419) message = 'La sesión ha caducado. Recarga la página.';
    else if (response.status === 401) message = 'Debes iniciar sesión de nuevo.';
    else if (response.status === 502) message = message || 'No se pudo conectar con el servidor de correo.';
    else if (!message) message = `Error del servidor (${response.status}).`;
    return new ApiError(response.status, message, errors);
}

async function request<T>(method: string, path: string, body?: unknown, query?: Record<string, unknown>): Promise<T> {
    let url = `${BASE}${path}`;
    if (query) {
        const params = new URLSearchParams();
        for (const [key, value] of Object.entries(query)) {
            if (value !== undefined && value !== null && value !== '') params.set(key, String(value));
        }
        const qs = params.toString();
        if (qs) url += `?${qs}`;
    }

    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...csrfHeaders(),
    };
    let payload: BodyInit | undefined;
    if (body instanceof FormData) {
        payload = body; // the browser sets the multipart boundary
    } else if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        payload = JSON.stringify(body);
    }

    let response: Response;
    try {
        response = await fetch(url, { method, headers, body: payload, credentials: 'same-origin' });
    } catch {
        throw new ApiError(0, 'Sin conexión con el servidor.');
    }
    if (!response.ok) throw await toApiError(response);
    if (response.status === 204) return undefined as T;
    const text = await response.text();
    return (text ? JSON.parse(text) : undefined) as T;
}

export function buildComposeForm(payload: ComposePayload, attachments: File[]): FormData {
    const form = new FormData();
    form.set('account_id', String(payload.account_id));
    form.set('mode', payload.mode);
    if (payload.source_message_id) form.set('source_message_id', String(payload.source_message_id));
    if (payload.draft_id) form.set('draft_id', String(payload.draft_id));
    for (const key of ['to', 'cc', 'bcc'] as const) {
        for (const address of payload[key]) form.append(`${key}[]`, address);
    }
    form.set('subject', payload.subject);
    form.set('html', payload.html);
    for (const file of attachments) form.append('attachments[]', file, file.name);
    return form;
}

const unwrap = <T>(value: T[] | { data: T[] }): T[] => (Array.isArray(value) ? value : value.data);

export const httpApi: MailApi = {
    accounts: async () => unwrap(await request<Account[] | { data: Account[] }>('GET', '/accounts')),
    providers: async () => unwrap(await request<ProviderPreset[] | { data: ProviderPreset[] }>('GET', '/providers')),
    testAccount: (input) => request('POST', '/accounts/test', input),
    createAccount: (input) => request('POST', '/accounts', input),
    updateAccount: (id, input) => request('PATCH', `/accounts/${id}`, input),
    deleteAccount: (id) => request('DELETE', `/accounts/${id}`),
    sync: (accountId) => request('POST', `/accounts/${accountId}/sync`),

    folders: async () => unwrap(await request<Folder[] | { data: Folder[] }>('GET', '/folders')),
    conversations: (query) =>
        request('GET', '/conversations', undefined, {
            view: query.view,
            folder_id: query.folder_id,
            account_id: query.account_id,
            q: query.q,
            cursor: query.cursor,
        }),
    thread: async (messageId, options) => {
        const result = await request<MessageDetail[] | { data: MessageDetail[] }>(
            'GET',
            `/messages/${messageId}/thread`,
            undefined,
            { images: options?.showImages ? 1 : undefined },
        );
        return unwrap(result);
    },

    act: (body) => request('POST', '/messages/actions', body),
    createLabel: (accountId, name) => request('POST', '/labels', { account_id: accountId, name }),
    renameLabel: (folderId, name) => request('PATCH', `/labels/${folderId}`, { name }),
    deleteLabel: (folderId) => request('DELETE', `/labels/${folderId}`),

    send: (payload, attachments) => request('POST', '/send', buildComposeForm(payload, attachments)),
    saveDraft: (payload, attachments) => request('POST', '/drafts', buildComposeForm(payload, attachments)),
    deleteDraft: (id) => request('DELETE', `/drafts/${id}`),
    contacts: async (q) => unwrap(await request<MailAddress[] | { data: MailAddress[] }>('GET', '/contacts', undefined, { q })),
};

let mockPromise: Promise<MailApi> | null = null;

function loadMock(): Promise<MailApi> {
    mockPromise ??= import('@/lib/mock').then((m) => m.mockApi);
    return mockPromise;
}

/**
 * The api the UI uses: HTTP by default, the in-browser mock when `?mock=1`
 * is (or was, for this tab) in the URL.
 */
export const api: MailApi = new Proxy({} as MailApi, {
    get(_target, name: string) {
        return async (...args: unknown[]) => {
            const impl = isMockEnabled() ? await loadMock() : httpApi;
            return (impl[name as keyof MailApi] as (...a: unknown[]) => Promise<unknown>)(...args);
        };
    },
});
