import type { ConversationSummary } from '@/types/mail';

export type Category = 'primary' | 'promotions' | 'social';

export const CATEGORIES: { key: Category; label: string; icon: string; color: string }[] = [
    { key: 'primary', label: 'Principal', icon: 'inbox', color: '#0b57d0' },
    { key: 'promotions', label: 'Promociones', icon: 'sell', color: '#188038' },
    { key: 'social', label: 'Social', icon: 'group', color: '#1a73e8' },
];

const SOCIAL_DOMAIN = /(github|gitlab|linkedin|facebook|twitter|instagram|slack|discord|reddit|youtube|tiktok|notion|jira|atlassian)/i;
const PROMO_LOCAL = /^(news|newsletter|promo|promos|promociones|ofertas|marketing|novedades|boletin|deals|campaign|mailing)/i;
const PROMO_SUBJECT = /(\d+\s?%|oferta|descuento|rebajas|gratis|newsletter|suscripci|precio anticipado|última hora)/i;

/**
 * Client-side heuristic for the Principal / Promociones / Social tabs. The
 * contract has no List-Unsubscribe flag, so we look at the sender address and
 * the subject. It only filters what the list shows; nothing is moved on the server.
 */
export function categorize(conversation: ConversationSummary): Category {
    const sender = conversation.participants[conversation.participants.length - 1]?.email ?? '';
    const [local = '', domain = ''] = sender.split('@');
    if (SOCIAL_DOMAIN.test(domain)) return 'social';
    if (PROMO_LOCAL.test(local) || PROMO_SUBJECT.test(conversation.subject)) return 'promotions';
    return 'primary';
}
