import type { ConversationSummary, Folder, FolderRole, ID, MessageAction } from '@/types/mail';
import { successText, useMail } from '@/store/mail';
import { useUi } from '@/store/ui';

const LABEL_COLORS = ['#d93025', '#e8710a', '#f9ab00', '#188038', '#129eaf', '#1a73e8', '#9334e6', '#c2185b', '#5f6368'];

/** Stable color for a label name (folders carry no color in the contract). */
export function labelColor(name: string): string {
    let hash = 0;
    for (const ch of name) hash = (hash * 31 + ch.charCodeAt(0)) >>> 0;
    return LABEL_COLORS[hash % LABEL_COLORS.length];
}

/** Every message id of the conversations (the server acts per message). */
export const messageIdsOf = (rows: ConversationSummary[]): ID[] => [...new Set(rows.flatMap((c) => c.message_ids ?? [c.id]))];

export type FolderTarget = { role: FolderRole } | { labelName: string } | { folderId: ID };

function resolveFolder(folders: Folder[], accountId: ID, target: FolderTarget): Folder | undefined {
    return folders.find((f) => {
        if (f.account_id !== accountId) return false;
        if ('role' in target) return f.role === target.role;
        if ('labelName' in target) return f.role === null && f.name.toLowerCase() === target.labelName.toLowerCase();
        return f.id === target.folderId;
    });
}

/**
 * Run an action over conversations of the list (optimistically). Actions that
 * need a destination folder are split per account, resolving the folder by role or label name.
 */
export async function actOnConversations(
    conversations: ConversationSummary[],
    action: MessageAction,
    target?: FolderTarget,
    options: { quiet?: boolean } = {},
): Promise<boolean> {
    if (conversations.length === 0) return false;
    const text = options.quiet ? undefined : successText(action, conversations.length);

    if (!target) {
        return useMail.getState().perform({ conversationIds: conversations.map((c) => c.id), messageIds: messageIdsOf(conversations), action, successText: text });
    }

    const { folders } = useMail.getState();
    const byAccount = new Map<ID, ConversationSummary[]>();
    for (const c of conversations) byAccount.set(c.account_id, [...(byAccount.get(c.account_id) ?? []), c]);

    const results: boolean[] = [];
    let skipped = 0;
    let first = true;
    for (const [accountId, rows] of byAccount) {
        const folder = resolveFolder(folders, accountId, target);
        if (!folder) {
            skipped += rows.length;
            continue;
        }
        const moved = action === 'move' && first && !options.quiet ? `${conversations.length === 1 ? 'Conversación movida' : `${conversations.length} conversaciones movidas`} a ${folder.name}` : undefined;
        first = false;
        results.push(await useMail.getState().perform({ conversationIds: rows.map((c) => c.id), messageIds: messageIdsOf(rows), action, targetFolderId: folder.id, successText: moved }));
    }
    if (skipped > 0) {
        useUi.getState().toast(`${skipped} ${skipped === 1 ? 'conversación' : 'conversaciones'} de otra cuenta no tienen esa carpeta o etiqueta.`, { kind: 'error' });
    }
    return results.length > 0 && results.every(Boolean);
}

/** Conversations the user means right now: the selection, or the keyboard cursor row. */
export function currentTargets(): ConversationSummary[] {
    const { list, selected, cursorId } = useMail.getState();
    if (selected.size > 0) return list.items.filter((c) => selected.has(c.id));
    if (cursorId !== null) return list.items.filter((c) => c.id === cursorId);
    return [];
}
