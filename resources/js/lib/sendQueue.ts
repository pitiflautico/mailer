import { api, type ComposePayload } from '@/lib/api';
import { errorMessage, useMail } from '@/store/mail';
import { useUi, type ComposeInit } from '@/store/ui';

export const UNDO_SEND_DELAY = 5000;

interface Pending {
    timer: ReturnType<typeof setTimeout>;
    payload: ComposePayload;
    files: File[];
}

const pending = new Set<Pending>();

function toInit(payload: ComposePayload, files: File[]): ComposeInit {
    return {
        mode: payload.mode,
        accountId: payload.account_id,
        sourceMessageId: payload.source_message_id,
        draftId: payload.draft_id,
        to: payload.to,
        cc: payload.cc,
        bcc: payload.bcc,
        subject: payload.subject,
        html: payload.html,
        attachments: files,
    };
}

/**
 * Client-side "undo send": the message is held for a few seconds and only then
 * posted. Undo (or a failure) reopens the compose window with the same content.
 */
export function queueSend(payload: ComposePayload, files: File[], delay: number = UNDO_SEND_DELAY): void {
    const ui = useUi.getState();
    const entry: Pending = { payload, files, timer: setTimeout(() => void flush(entry), delay) };
    pending.add(entry);

    ui.toast('Mensaje enviado', {
        duration: delay,
        action: {
            label: 'Deshacer',
            run: () => {
                if (!pending.delete(entry)) return; // already on its way
                clearTimeout(entry.timer);
                useUi.getState().openCompose(toInit(payload, files));
                useUi.getState().toast('Envío cancelado');
            },
        },
    });
}

async function flush(entry: Pending): Promise<void> {
    if (!pending.delete(entry)) return;
    try {
        await api.send(entry.payload, entry.files);
        // The Sent copy is already cached by the server; syncing the account also
        // brings in anything delivered back to it (mail to yourself, auto-replies).
        const mail = useMail.getState();
        const account = mail.accounts.filter((a) => a.id === entry.payload.account_id);
        void mail.sync(account.length > 0 ? account : undefined, { quiet: true });
    } catch (e) {
        useUi.getState().toast(`No se pudo enviar el mensaje: ${errorMessage(e)}`, {
            kind: 'error',
            duration: 0,
            action: { label: 'Reabrir', run: () => useUi.getState().openCompose(toInit(entry.payload, entry.files)) },
        });
    }
}

export const hasPendingSends = (): boolean => pending.size > 0;

if (typeof window !== 'undefined') {
    window.addEventListener('beforeunload', (event) => {
        if (pending.size > 0) event.preventDefault();
    });
}
