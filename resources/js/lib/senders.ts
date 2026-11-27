import type { MailAddress } from '@/types/mail';
import { displayName } from '@/lib/compose';

/**
 * Sender column text, Gmail style: "Ana", "Ana, yo", "Ana, ..., Marcos" (first names when several people).
 */
export function senderLabel(participants: MailAddress[], ownEmails: string[]): string {
    if (participants.length === 0) return '';
    const own = new Set(ownEmails.map((e) => e.toLowerCase()));
    const several = participants.length > 1;
    const names = participants.map((p) => {
        if (own.has(p.email.toLowerCase())) return 'yo';
        const name = displayName(p);
        return several ? name.split(/\s+/)[0] : name;
    });
    if (names.length <= 3) return names.join(', ');
    return `${names[0]}, ..., ${names[names.length - 1]}`;
}
