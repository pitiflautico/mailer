import { categorize } from '@/lib/categories';
import { useMail } from '@/store/mail';
import { useUi } from '@/store/ui';
import type { ConversationSummary } from '@/types/mail';

/** Rows currently shown in the list (after the inbox category tab filter). */
export function getVisibleItems(): ConversationSummary[] {
    const { list, route } = useMail.getState();
    const tabs = route.view === 'inbox' && !route.folderId && !route.q;
    if (!tabs) return list.items;
    const { category } = useUi.getState();
    return list.items.filter((c) => categorize(c) === category);
}
