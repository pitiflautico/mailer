import { memo } from 'react';
import { actOnConversations } from '@/lib/actions';
import { formatListDate } from '@/lib/dates';
import { useIsDesktop } from '@/hooks/useMediaQuery';
import { senderLabel } from '@/lib/senders';
import { useMail } from '@/store/mail';
import type { ConversationSummary, MailView } from '@/types/mail';
import { Avatar, Icon, IconButton, LabelChip, colorFor, focusRing } from './ui';

interface Props {
    conversation: ConversationSummary;
    selected: boolean;
    cursor: boolean;
    view: MailView;
    ownEmails: string[];
    onOpen: (conversation: ConversationSummary) => void;
}

function RowCheckbox({ conversation, selected }: { conversation: ConversationSummary; selected: boolean }) {
    return (
        <label className="flex h-10 w-8 shrink-0 cursor-pointer items-center justify-center">
            <input
                type="checkbox"
                checked={selected}
                onChange={() => useMail.getState().select({ type: 'toggle', id: conversation.id })}
                aria-label={`Seleccionar conversación: ${conversation.subject}`}
                className="size-[18px] cursor-pointer accent-accent"
            />
        </label>
    );
}

function StarButton({ conversation }: { conversation: ConversationSummary }) {
    const flagged = conversation.is_flagged;
    return (
        <button
            type="button"
            aria-pressed={flagged}
            aria-label={flagged ? 'Quitar destacado' : 'Destacar'}
            title={flagged ? 'Destacado' : 'No destacado'}
            onClick={() => void actOnConversations([conversation], flagged ? 'unstar' : 'star', undefined, { quiet: true })}
            className={`flex h-10 w-8 shrink-0 items-center justify-center rounded-full hover:bg-black/8 ${flagged ? 'text-[#f4b400]' : 'text-[#747775]'} ${focusRing}`}
        >
            <Icon name="star" size={20} fill={flagged} />
        </button>
    );
}

function ConversationRowImpl({ conversation: c, selected, cursor, view, ownEmails, onOpen }: Props) {
    const desktop = useIsDesktop();
    const unread = !c.is_seen;
    const date = formatListDate(c.date);
    const senders = view === 'drafts' ? 'Borrador' : senderLabel(c.participants, ownEmails);
    const bold = unread ? 'font-bold text-[#1f1f1f]' : 'text-[#1f1f1f]';
    const bg = selected ? 'bg-selected' : unread ? 'bg-white' : 'bg-row-read';
    const trashView = view === 'trash';
    const label = `${unread ? 'No leído. ' : ''}${senders}. ${c.subject}. ${date}`;

    const quiet = { quiet: false };
    const hoverActions = (
        <div className="absolute inset-y-0 right-2 hidden items-center gap-0.5 bg-inherit pl-2 group-focus-within:flex group-hover:flex">
            <IconButton icon="archive" label="Archivar" iconSize={20} className="h-9 w-9" onClick={() => void actOnConversations([c], 'archive', undefined, quiet)} />
            <IconButton
                icon={trashView ? 'delete_forever' : 'delete'}
                label={trashView ? 'Eliminar definitivamente' : 'Eliminar'}
                iconSize={20}
                className="h-9 w-9"
                onClick={() => void actOnConversations([c], trashView ? 'delete_forever' : 'trash', undefined, quiet)}
            />
            <IconButton
                icon={unread ? 'drafts' : 'mark_email_unread'}
                label={unread ? 'Marcar como leído' : 'Marcar como no leído'}
                iconSize={20}
                className="h-9 w-9"
                onClick={() => void actOnConversations([c], unread ? 'read' : 'unread', undefined, { quiet: true })}
            />
            <IconButton icon="schedule" label="Posponer (próximamente)" iconSize={20} className="h-9 w-9" disabled />
        </div>
    );

    if (!desktop) {
        return (
            <li data-conversation={c.id} className={`relative flex items-start gap-3 border-b border-line/70 px-4 py-2.5 ${bg} ${cursor ? 'ring-2 ring-accent ring-inset' : ''}`}>
                <button type="button" aria-label={`Seleccionar conversación: ${c.subject}`} aria-pressed={selected} onClick={() => useMail.getState().select({ type: 'toggle', id: c.id })} className={`mt-0.5 rounded-full ${focusRing}`}>
                    {selected ? (
                        <span className="flex size-10 items-center justify-center rounded-full bg-accent text-white"><Icon name="check" size={20} /></span>
                    ) : (
                        <Avatar name={c.participants[c.participants.length - 1]?.name || c.participants[c.participants.length - 1]?.email || '?'} color={colorFor(c.participants[c.participants.length - 1]?.email ?? 'x')} size={40} />
                    )}
                </button>
                <button type="button" aria-label={label} onClick={() => onOpen(c)} className={`flex min-w-0 flex-1 flex-col text-left ${focusRing}`}>
                    <span className="flex items-baseline gap-2">
                        <span className={`flex-1 truncate text-[15px] ${bold}`}>{senders}{c.message_count > 1 && <span className="ml-1 text-xs font-normal text-[#5f6368]">{c.message_count}</span>}</span>
                        <span className={`shrink-0 text-xs ${unread ? 'font-bold' : 'text-[#5f6368]'}`}>{date}</span>
                    </span>
                    <span className={`truncate text-sm ${unread ? 'font-medium text-[#1f1f1f]' : 'text-[#444746]'}`}>{c.subject}</span>
                    <span className="truncate text-sm text-[#5f6368]">{c.snippet}</span>
                </button>
                <span className="flex flex-col items-center gap-1">
                    <StarButton conversation={c} />
                    {c.has_attachments && <Icon name="attach_file" size={16} className="text-[#5f6368]" />}
                </span>
            </li>
        );
    }

    return (
        <li
            data-conversation={c.id}
            className={`group relative flex h-10 items-center border-b border-line/70 pr-4 pl-2 hover:z-10 hover:shadow-row ${bg} ${cursor ? 'shadow-[inset_3px_0_0_0_#0b57d0]' : ''}`}
        >
            <RowCheckbox conversation={c} selected={selected} />
            <StarButton conversation={c} />
            <button type="button" aria-label={label} onClick={() => onOpen(c)} className={`ml-1 flex h-full min-w-0 flex-1 items-center text-left text-sm ${focusRing}`}>
                <span className={`w-[200px] shrink-0 truncate pr-4 ${bold} ${view === 'drafts' ? 'text-[#c5221f]' : ''}`}>
                    {senders}
                    {c.message_count > 1 && <span className="ml-1 text-xs font-normal text-[#5f6368]">{c.message_count}</span>}
                </span>
                <span className="flex min-w-0 flex-1 items-center gap-2 pr-4">
                    {c.labels.slice(0, 2).map((l) => (
                        <LabelChip key={l.folder_id} name={l.name} />
                    ))}
                    <span className="truncate">
                        <span className={bold}>{c.subject}</span>
                        {c.snippet && <span className="text-[#5f6368]"> - {c.snippet}</span>}
                    </span>
                </span>
                {c.has_attachments && <Icon name="attach_file" size={18} className="mr-3 text-[#5f6368]" />}
                <span className={`w-[64px] shrink-0 text-right text-xs ${unread ? 'font-bold text-[#1f1f1f]' : 'text-[#444746]'} group-focus-within:invisible group-hover:invisible`}>{date}</span>
            </button>
            {hoverActions}
        </li>
    );
}

export const ConversationRow = memo(ConversationRowImpl);
