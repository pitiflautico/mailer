import { api } from '@/lib/api';
import { openConversation } from '@/lib/nav';
import { errorMessage, useMail } from '@/store/mail';
import { useUi } from '@/store/ui';
import type { ConversationSummary, MailView } from '@/types/mail';

/** Open a list row: a thread, or the compose window when it is a draft. */
export async function openRow(c: ConversationSummary, view: MailView): Promise<void> {
    useMail.getState().setCursor(c.id);
    if (view !== 'drafts') {
        openConversation(c.id);
        return;
    }
    try {
        const [draft] = await api.thread(c.id);
        useUi.getState().openCompose({
            mode: 'new',
            accountId: c.account_id,
            draftId: draft.id,
            to: draft.to.map((a) => a.email),
            cc: draft.cc.map((a) => a.email),
            subject: draft.subject,
            html: draft.html ?? '',
        });
    } catch (e) {
        useUi.getState().toast(`No se pudo abrir el borrador: ${errorMessage(e)}`, { kind: 'error' });
    }
}
