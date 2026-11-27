import type {
    Account,
    ConversationSummary,
    Folder,
    ID,
    MailAddress,
    MessageDetail,
    Paginated,
} from '@/types/mail';
import { ApiError, attachmentUrl, type ConversationQuery, type MailApi } from '@/lib/api';
import { buildMockState, PROVIDERS, recount, type MockMessage, type MockState } from './data';

const PAGE_SIZE = 25;

const sleep = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms));

function toSummary(group: MockMessage[], folders: Folder[]): ConversationSummary {
    const sorted = [...group].sort((a, b) => a.date.localeCompare(b.date));
    const latest = sorted[sorted.length - 1];
    const seen = new Set<string>();
    const participants: MailAddress[] = [];
    for (const m of sorted) {
        if (!seen.has(m.from.email)) {
            seen.add(m.from.email);
            participants.push(m.from);
        }
    }
    const labelIds = new Set(group.flatMap((m) => m.label_ids));
    return {
        id: latest.id,
        account_id: latest.account_id,
        folder_id: latest.folder_id,
        thread_key: latest.thread_key,
        subject: sorted[0].subject.replace(/^Re:\s*/i, ''),
        snippet: latest.text.slice(0, 140),
        participants,
        message_count: group.length,
        date: latest.date,
        is_seen: group.every((m) => m.is_seen),
        is_flagged: group.some((m) => m.is_flagged),
        has_attachments: group.some((m) => m.attachments.length > 0),
        labels: folders.filter((f) => f.role === null && labelIds.has(f.id)).map((f) => ({ folder_id: f.id, name: f.name })),
    };
}

/**
 * In-browser implementation of the /mail/api contract, with latency and some
 * failure triggers: a subject containing "[fail]" makes send answer 502.
 */
export function createMockApi(options: { latency?: number; now?: number } = {}): MailApi & { state: MockState } {
    const state = buildMockState(options.now);
    const latency = options.latency ?? 220;
    const delay = () => (latency > 0 ? sleep(latency * (0.5 + Math.random())) : Promise.resolve());

    const roleFolder = (accountId: ID, role: string) => state.folders.find((f) => f.account_id === accountId && f.role === role)!;
    const refresh = () => {
        state.folders = recount(state.folders, state.messages);
    };
    const meOf = (accountId: ID): MailAddress => {
        const a = state.accounts.find((x) => x.id === accountId)!;
        return { email: a.email, name: 'Daniel Pérez' };
    };

    function matches(m: MockMessage, query: ConversationQuery): boolean {
        const folder = state.folders.find((f) => f.id === m.folder_id)!;
        if (query.account_id && m.account_id !== query.account_id) return false;
        if (query.folder_id) {
            const target = state.folders.find((f) => f.id === query.folder_id);
            if (!target) return false;
            const inside = target.role === null ? m.label_ids.includes(target.id) : m.folder_id === target.id;
            if (!inside || folder.role === 'trash' || folder.role === 'junk') return false;
        } else {
            const view = query.view ?? 'inbox';
            const role = folder.role;
            if (view === 'inbox' && role !== 'inbox') return false;
            if (view === 'unread' && (role !== 'inbox' || m.is_seen)) return false;
            if (view === 'starred' && (!m.is_flagged || role === 'trash' || role === 'junk')) return false;
            if (view === 'sent' && role !== 'sent') return false;
            if (view === 'drafts' && role !== 'drafts') return false;
            if (view === 'spam' && role !== 'junk') return false;
            if (view === 'trash' && role !== 'trash') return false;
            if (view === 'all' && (role === 'trash' || role === 'junk')) return false;
        }
        if (query.q) {
            const needle = query.q.toLowerCase();
            const hay = `${m.subject} ${m.from.name} ${m.from.email} ${m.text}`.toLowerCase();
            if (!hay.includes(needle)) return false;
        }
        return true;
    }

    /** Ids of the message plus its siblings living in the same folder (like a real conversation action). */
    function expand(ids: ID[]): MockMessage[] {
        const out = new Map<ID, MockMessage>();
        for (const id of ids) {
            const m = state.messages.find((x) => x.id === id);
            if (!m) continue;
            for (const sibling of state.messages) {
                if (sibling.account_id === m.account_id && sibling.thread_key === m.thread_key && sibling.folder_id === m.folder_id) {
                    out.set(sibling.id, sibling);
                }
            }
        }
        return [...out.values()];
    }

    function toDetail(m: MockMessage, showImages: boolean): MessageDetail {
        const html = showImages ? m.html : m.html.replace(/<img[^>]*data-remote="1"[^>]*>/g, '');
        return {
            id: m.id,
            account_id: m.account_id,
            folder_id: m.folder_id,
            message_id: `${m.id}@mock.local`,
            subject: m.subject,
            from: m.from,
            to: m.to,
            cc: m.cc,
            reply_to: null,
            date: m.date,
            is_seen: m.is_seen,
            is_flagged: m.is_flagged,
            html,
            text: m.text,
            remote_images_blocked: !showImages && html !== m.html,
            attachments: m.attachments.map((a) => ({ ...a, url: attachmentUrl(m.id, a.index) })),
        };
    }

    const api: MailApi & { state: MockState } = {
        state,

        async accounts() {
            await delay();
            return structuredClone(state.accounts);
        },
        async providers() {
            await delay();
            return PROVIDERS;
        },
        async testAccount() {
            await delay();
            return { incoming: true, outgoing: true };
        },
        async createAccount(input) {
            await delay();
            const account: Account = {
                id: Math.max(0, ...state.accounts.map((a) => a.id)) + 1,
                name: String(input.name ?? 'Nueva cuenta'),
                email: String(input.email ?? 'nueva@example.com'),
                color: (input.color as string) ?? null,
                incoming_driver: 'imap',
                outgoing_driver: 'smtp',
                last_synced_at: null,
                last_error: null,
            };
            state.accounts.push(account);
            return account;
        },
        async updateAccount(id, input) {
            await delay();
            const account = state.accounts.find((a) => a.id === id);
            if (!account) throw new ApiError(404, 'Cuenta no encontrada.');
            Object.assign(account, { name: input.name ?? account.name, color: input.color ?? account.color });
            return { ...account };
        },
        async deleteAccount(id) {
            await delay();
            state.accounts = state.accounts.filter((a) => a.id !== id);
        },
        async sync(accountId) {
            await delay();
            await delay();
            const account = state.accounts.find((a) => a.id === accountId);
            if (!account) throw new ApiError(404, 'Cuenta no encontrada.');
            account.last_synced_at = new Date().toISOString();
            const n = state.nextId++;
            state.messages.push({
                id: n,
                account_id: accountId,
                folder_id: roleFolder(accountId, 'inbox').id,
                thread_key: `mock-sync-${n}`,
                subject: `Mensaje nuevo recibido (${new Date().toLocaleTimeString('es-ES')})`,
                from: { name: 'Servidor de pruebas', email: 'sync@mock.local' },
                to: [meOf(accountId)],
                cc: [],
                date: new Date().toISOString(),
                is_seen: false,
                is_flagged: false,
                html: '<p>Este mensaje se genera cada vez que sincronizas en modo demo.</p>',
                text: 'Este mensaje se genera cada vez que sincronizas en modo demo.',
                attachments: [],
                label_ids: [],
            });
            refresh();
        },

        async folders() {
            await delay();
            return structuredClone(state.folders);
        },
        async conversations(query): Promise<Paginated<ConversationSummary>> {
            await delay();
            const groups = new Map<string, MockMessage[]>();
            for (const m of state.messages) {
                if (!matches(m, query)) continue;
                const key = `${m.account_id}:${m.thread_key}`;
                const list = groups.get(key);
                if (list) list.push(m);
                else groups.set(key, [m]);
            }
            const summaries = [...groups.values()]
                .map((g) => toSummary(g, state.folders))
                .sort((a, b) => (b.date ?? '').localeCompare(a.date ?? ''));
            const offset = query.cursor ? Number(query.cursor) : 0;
            const slice = summaries.slice(offset, offset + PAGE_SIZE);
            const next = offset + PAGE_SIZE;
            return { data: slice, next_cursor: next < summaries.length ? String(next) : null };
        },
        async thread(messageId, opts) {
            await delay();
            const base = state.messages.find((m) => m.id === messageId);
            if (!base) throw new ApiError(404, 'Mensaje no encontrado.');
            return state.messages
                .filter((m) => m.account_id === base.account_id && m.thread_key === base.thread_key)
                .sort((a, b) => a.date.localeCompare(b.date))
                .map((m) => toDetail(m, !!opts?.showImages));
        },

        async act({ ids, action, target_folder_id }) {
            await delay();
            for (const m of expand(ids)) {
                switch (action) {
                    case 'read': m.is_seen = true; break;
                    case 'unread': m.is_seen = false; break;
                    case 'star': m.is_flagged = true; break;
                    case 'unstar': m.is_flagged = false; break;
                    case 'archive': m.folder_id = roleFolder(m.account_id, 'archive').id; break;
                    case 'trash': m.folder_id = roleFolder(m.account_id, 'trash').id; break;
                    case 'spam': m.folder_id = roleFolder(m.account_id, 'junk').id; break;
                    case 'not_spam': m.folder_id = roleFolder(m.account_id, 'inbox').id; break;
                    case 'delete_forever': state.messages = state.messages.filter((x) => x.id !== m.id); break;
                    case 'move': {
                        const target = state.folders.find((f) => f.id === target_folder_id);
                        if (!target || target.account_id !== m.account_id) throw new ApiError(422, 'Carpeta de destino no válida para esta cuenta.');
                        m.folder_id = target.id;
                        break;
                    }
                    case 'label': {
                        const target = state.folders.find((f) => f.id === target_folder_id);
                        if (!target || target.account_id !== m.account_id) throw new ApiError(422, 'Esa etiqueta no pertenece a la cuenta del mensaje.');
                        if (!m.label_ids.includes(target.id)) m.label_ids.push(target.id);
                        break;
                    }
                    case 'unlabel': m.label_ids = m.label_ids.filter((l) => l !== target_folder_id); break;
                }
            }
            refresh();
        },
        async createLabel(accountId, name) {
            await delay();
            if (state.folders.some((f) => f.account_id === accountId && f.role === null && f.name.toLowerCase() === name.toLowerCase())) {
                throw new ApiError(422, 'Ya existe una etiqueta con ese nombre.', { name: ['Ya existe una etiqueta con ese nombre.'] });
            }
            const folder: Folder = { id: Math.max(...state.folders.map((f) => f.id)) + 1, account_id: accountId, path: `Labels/${name}`, name, role: null, total_count: 0, unseen_count: 0 };
            state.folders.push(folder);
            return { ...folder };
        },
        async renameLabel(folderId, name) {
            await delay();
            const folder = state.folders.find((f) => f.id === folderId);
            if (!folder) throw new ApiError(404, 'Etiqueta no encontrada.');
            folder.name = name;
            return { ...folder };
        },
        async deleteLabel(folderId) {
            await delay();
            state.folders = state.folders.filter((f) => f.id !== folderId);
            for (const m of state.messages) m.label_ids = m.label_ids.filter((l) => l !== folderId);
        },

        async send(payload, attachments) {
            await delay();
            await delay();
            if (/\[fail\]/i.test(payload.subject)) throw new ApiError(502, 'No se pudo conectar con el servidor SMTP.');
            if (payload.to.length === 0) throw new ApiError(422, 'Indica al menos un destinatario.', { to: ['Indica al menos un destinatario.'] });
            const me = meOf(payload.account_id);
            const n = state.nextId++;
            state.messages.push({
                id: n,
                account_id: payload.account_id,
                folder_id: roleFolder(payload.account_id, 'sent').id,
                thread_key: payload.source_message_id
                    ? (state.messages.find((m) => m.id === payload.source_message_id)?.thread_key ?? `mock-sent-${n}`)
                    : `mock-sent-${n}`,
                subject: payload.subject || '(sin asunto)',
                from: me,
                to: payload.to.map((email) => ({ email, name: '' })),
                cc: payload.cc.map((email) => ({ email, name: '' })),
                date: new Date().toISOString(),
                is_seen: true,
                is_flagged: false,
                html: payload.html,
                text: payload.html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim(),
                attachments: attachments.map((f, index) => ({ index, filename: f.name, content_type: f.type || 'application/octet-stream', size: f.size, inline: false })),
                label_ids: [],
            });
            if (payload.draft_id) state.messages = state.messages.filter((m) => m.id !== payload.draft_id);
            refresh();
        },
        async saveDraft(payload) {
            await delay();
            const html = payload.html;
            const existing = payload.draft_id ? state.messages.find((m) => m.id === payload.draft_id) : undefined;
            const text = html.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
            if (existing) {
                Object.assign(existing, { subject: payload.subject, html, text, to: payload.to.map((email) => ({ email, name: '' })), date: new Date().toISOString() });
                return { id: existing.id };
            }
            const n = state.nextId++;
            state.messages.push({
                id: n,
                account_id: payload.account_id,
                folder_id: roleFolder(payload.account_id, 'drafts').id,
                thread_key: `mock-draft-${n}`,
                subject: payload.subject,
                from: meOf(payload.account_id),
                to: payload.to.map((email) => ({ email, name: '' })),
                cc: [],
                date: new Date().toISOString(),
                is_seen: true,
                is_flagged: false,
                html,
                text,
                attachments: [],
                label_ids: [],
            });
            refresh();
            return { id: n };
        },
        async deleteDraft(id) {
            await delay();
            state.messages = state.messages.filter((m) => m.id !== id);
            refresh();
        },
        async contacts(q) {
            await delay();
            const needle = q.trim().toLowerCase();
            if (!needle) return [];
            const found = new Map<string, MailAddress>();
            for (const m of state.messages) {
                for (const a of [m.from, ...m.to, ...m.cc]) {
                    if (a.email === 'sync@mock.local') continue;
                    if (`${a.name} ${a.email}`.toLowerCase().includes(needle)) found.set(a.email, a);
                }
            }
            return [...found.values()].slice(0, 8);
        },
    };
    return api;
}

export const mockApi = createMockApi();
