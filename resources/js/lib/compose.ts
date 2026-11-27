import type { Account, ComposeMode, MailAddress, MessageDetail } from '@/types/mail';
import { useUi, type ComposeInit } from '@/store/ui';
import { useMail } from '@/store/mail';
import { formatFullDate } from '@/lib/dates';

/** Open a blank compose window, sending from the selected account (or the first one). */
export function startCompose(): void {
    const { accounts, route } = useMail.getState();
    useUi.getState().openCompose({ mode: 'new', accountId: route.accountId ?? accounts[0]?.id ?? null });
}

export function escapeHtml(text: string): string {
    return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

export function displayName(address: MailAddress | null): string {
    if (!address) return 'Desconocido';
    return address.name?.trim() || address.email.split('@')[0];
}

export function formatAddress(address: MailAddress): string {
    return address.name ? `${address.name} <${address.email}>` : address.email;
}

const EMAIL = /^[^\s@<>]+@[^\s@<>]+\.[^\s@<>]+$/;
export const isValidEmail = (value: string): boolean => EMAIL.test(value.trim());

function prefixed(subject: string, prefix: 'Re' | 'Fwd'): string {
    const re = prefix === 'Re' ? /^\s*(re|rv)\s*:/i : /^\s*(fwd?|rv)\s*:/i;
    return re.test(subject) ? subject : `${prefix}: ${subject}`;
}

function quote(message: MessageDetail, mode: ComposeMode): string {
    const body = message.html ?? `<pre style="white-space:pre-wrap">${escapeHtml(message.text ?? '')}</pre>`;
    const when = formatFullDate(message.date).replace(/\s\(.*\)$/, '');
    if (mode === 'forward') {
        const lines = [
            '---------- Mensaje reenviado ----------',
            `De: ${message.from ? formatAddress(message.from) : ''}`,
            `Fecha: ${when}`,
            `Asunto: ${message.subject}`,
            `Para: ${message.to.map(formatAddress).join(', ')}`,
        ];
        return `<br><div>${lines.map(escapeHtml).join('<br>')}</div><br>${body}`;
    }
    const who = message.from ? formatAddress(message.from) : 'el remitente';
    return `<br><div>El ${escapeHtml(when)}, ${escapeHtml(who)} escribió:</div><blockquote style="margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex">${body}</blockquote>`;
}

/** Initial state of a compose window answering/forwarding `message`. */
export function buildReply(message: MessageDetail, mode: Exclude<ComposeMode, 'new'>, accounts: Account[]): ComposeInit {
    const account = accounts.find((a) => a.id === message.account_id);
    const me = account?.email.toLowerCase();
    const notMe = (e: string) => e.toLowerCase() !== me;
    const fromMe = message.from !== null && message.from.email.toLowerCase() === me;

    let to: string[] = [];
    let cc: string[] = [];
    if (mode === 'reply' || mode === 'reply_all') {
        // Answering my own message means writing to its recipients again.
        const primary = fromMe ? message.to.map((a) => a.email) : [message.reply_to?.email ?? message.from?.email].filter((e): e is string => !!e);
        to = primary;
        if (mode === 'reply_all') {
            to = [...new Set([...primary, ...(fromMe ? [] : message.to.map((a) => a.email))].filter(notMe))];
            cc = [...new Set(message.cc.map((a) => a.email).filter((e) => notMe(e) && !to.includes(e)))];
        }
    }

    return {
        mode,
        accountId: message.account_id,
        sourceMessageId: message.id,
        to,
        cc,
        subject: prefixed(message.subject, mode === 'forward' ? 'Fwd' : 'Re'),
        html: quote(message, mode),
    };
}
