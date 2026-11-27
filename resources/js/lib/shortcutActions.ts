import { actOnConversations, currentTargets } from '@/lib/actions';
import { startCompose } from '@/lib/compose';
import { closeConversation, navigate } from '@/lib/nav';
import { openRow } from '@/lib/openRow';
import type { ShortcutCommand } from '@/lib/shortcuts';
import { getVisibleItems } from '@/lib/visible';
import { successText, useMail } from '@/store/mail';
import { useUi } from '@/store/ui';
import type { MessageAction } from '@/types/mail';

const SEARCH_ID = 'mail-search';

function moveCursor(delta: 1 | -1): void {
    const { cursorId, route, thread } = useMail.getState();
    const items = getVisibleItems();
    if (items.length === 0) return;
    // In a thread j/k go to the next/previous conversation, like Gmail.
    const currentId = route.conversationId !== null ? (cursorId ?? thread.id) : cursorId;
    const index = items.findIndex((c) => c.id === currentId);
    const next = items[index === -1 ? (delta === 1 ? 0 : items.length - 1) : Math.min(items.length - 1, Math.max(0, index + delta))];
    useMail.getState().setCursor(next.id);
    if (route.conversationId !== null && next.id !== route.conversationId) navigate({ conversationId: next.id }, { replace: true });
}

async function actOnThreadOrList(action: MessageAction, leaves: boolean): Promise<void> {
    const { route, thread } = useMail.getState();
    if (route.conversationId !== null && thread.id !== null) {
        const ids = thread.messages.map((m) => m.id);
        if (ids.length === 0) return;
        void useMail.getState().perform({ conversationIds: [thread.id], messageIds: ids, action, successText: successText(action, 1) });
        if (leaves) closeConversation();
        return;
    }
    await actOnConversations(currentTargets(), action);
}

/** Execute a keyboard command against the current state. Returns true if it did something (so the key is consumed). */
export function runShortcut(command: ShortcutCommand): boolean {
    const state = useMail.getState();
    const ui = useUi.getState();
    const inThread = state.route.conversationId !== null;

    switch (command) {
        case 'compose':
            startCompose();
            return true;
        case 'next':
            moveCursor(1);
            return true;
        case 'prev':
            moveCursor(-1);
            return true;
        case 'open': {
            if (inThread) return false;
            const row = getVisibleItems().find((c) => c.id === state.cursorId);
            if (!row) return false;
            void openRow(row, state.route.view);
            return true;
        }
        case 'back':
            if (!inThread) return false;
            closeConversation();
            return true;
        case 'archive':
            void actOnThreadOrList('archive', true);
            return true;
        case 'trash':
            void actOnThreadOrList(state.route.view === 'trash' ? 'delete_forever' : 'trash', true);
            return true;
        case 'spam':
            void actOnThreadOrList(state.route.view === 'spam' ? 'not_spam' : 'spam', true);
            return true;
        case 'markUnread':
            void actOnThreadOrList('unread', true);
            return true;
        case 'star': {
            if (inThread && state.thread.id !== null) {
                const all = state.thread.messages.every((m) => m.is_flagged);
                void actOnThreadOrList(all ? 'unstar' : 'star', false);
            } else {
                const rows = currentTargets();
                void actOnConversations(rows, rows.every((c) => c.is_flagged) ? 'unstar' : 'star', undefined, { quiet: true });
            }
            return true;
        }
        case 'reply':
        case 'replyAll':
        case 'forward':
            if (!inThread) return false;
            ui.requestReply(command === 'replyAll' ? 'reply_all' : command === 'forward' ? 'forward' : 'reply');
            return true;
        case 'select':
            if (inThread || state.cursorId === null) return false;
            state.select({ type: 'toggle', id: state.cursorId });
            return true;
        case 'search':
            document.getElementById(SEARCH_ID)?.focus();
            return true;
        case 'help':
            ui.setHelpOpen(true);
            return true;
        case 'escape':
            if (ui.helpOpen) ui.setHelpOpen(false);
            else if (document.activeElement?.id === SEARCH_ID) (document.activeElement as HTMLElement).blur();
            else if (state.selected.size > 0) state.select({ type: 'clear' });
            else return false;
            return true;
    }
}
