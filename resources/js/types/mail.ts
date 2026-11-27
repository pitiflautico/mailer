/**
 * JSON contract between the webmail backend (/mail/api/*) and the React UI.
 * Frozen for the parallel feature branches: change it only together with the
 * backend and mention it in the PR. See docs/webmail/CONTRACT.md.
 */

export type ID = number;

export interface MailAddress {
    email: string;
    name: string;
}

export type IncomingDriver = 'imap' | 'mailcore';
export type OutgoingDriver = 'smtp' | 'mailjet' | 'mailcore';

export interface Account {
    id: ID;
    name: string;
    email: string;
    color: string | null;
    incoming_driver: IncomingDriver;
    outgoing_driver: OutgoingDriver;
    last_synced_at: string | null; // ISO-8601
    last_error: string | null;
}

/** A provider preset shown in "Add account" (MailCore server, Gmail, Outlook, custom...). */
export interface ProviderPreset {
    key: string;
    label: string;
    incoming_driver: IncomingDriver;
    incoming: Record<string, string | number | boolean>; // prefilled, non-secret fields
    outgoing_driver: OutgoingDriver;
    outgoing: Record<string, string | number | boolean>;
    help: string | null; // e.g. "Gmail needs an app password"
}

export type FolderRole = 'inbox' | 'sent' | 'drafts' | 'trash' | 'junk' | 'archive' | 'all' | 'flagged';

export interface Folder {
    id: ID;
    account_id: ID;
    path: string;
    name: string;
    role: FolderRole | null; // null => user label
    total_count: number;
    unseen_count: number;
}

/** Virtual views that span folders/accounts, like Gmail's sidebar. */
export type MailView = 'inbox' | 'starred' | 'unread' | 'sent' | 'drafts' | 'all' | 'spam' | 'trash';

/** One row of the message list: a conversation, represented by its latest message. */
export interface ConversationSummary {
    id: ID; // latest message id in the conversation (within the listed folder/view)
    account_id: ID;
    folder_id: ID;
    thread_key: string;
    subject: string;
    snippet: string | null;
    participants: MailAddress[]; // senders, oldest first, deduplicated
    message_count: number;
    date: string | null; // ISO-8601 of latest message
    is_seen: boolean; // false if any message in the conversation is unseen
    is_flagged: boolean;
    has_attachments: boolean;
    labels: { folder_id: ID; name: string }[]; // user-label folders containing the conversation
    /**
     * Ids of every message of the conversation (within the listed folder/view).
     * Actions are per message id, so the UI needs them to act on a whole conversation
     * without loading the thread. Optional: the UI falls back to `[id]`.
     */
    message_ids?: ID[];
}

export interface Paginated<T> {
    data: T[];
    next_cursor: string | null;
}

export interface AttachmentMeta {
    index: number;
    filename: string;
    content_type: string;
    size: number;
    inline: boolean;
    url: string; // download URL
}

export interface MessageDetail {
    id: ID;
    account_id: ID;
    folder_id: ID;
    message_id: string | null;
    subject: string;
    from: MailAddress | null;
    to: MailAddress[];
    cc: MailAddress[];
    reply_to: MailAddress | null;
    date: string | null;
    is_seen: boolean;
    is_flagged: boolean;
    html: string | null; // ALREADY SANITIZED server-side; still render in a sandboxed iframe
    text: string | null;
    remote_images_blocked: boolean;
    attachments: AttachmentMeta[];
}

export type MessageAction =
    | 'read'
    | 'unread'
    | 'star'
    | 'unstar'
    | 'archive'
    | 'trash'
    | 'spam'
    | 'not_spam'
    | 'delete_forever'
    | 'move'
    | 'label'
    | 'unlabel';

export interface ActionRequest {
    ids: ID[]; // message ids; conversation actions send every id of the conversation
    action: MessageAction;
    target_folder_id?: ID; // move | label | unlabel
}

export type ComposeMode = 'new' | 'reply' | 'reply_all' | 'forward';

/** Sent as multipart/form-data (attachments[] are files). */
export interface SendRequest {
    account_id: ID;
    mode: ComposeMode;
    source_message_id?: ID; // reply/forward source
    draft_id?: ID; // draft to delete after sending
    to: string[];
    cc: string[];
    bcc: string[];
    subject: string;
    html: string;
}
