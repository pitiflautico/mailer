import { create } from 'zustand';
import type { ComposeMode, ID } from '@/types/mail';
import type { Category } from '@/lib/categories';

export interface Toast {
    id: number;
    text: string;
    kind: 'info' | 'error';
    action?: { label: string; run: () => void };
    duration: number; // ms; 0 = sticky
}

/** What a compose window starts with. Attachments are Files, so this lives in memory only. */
export interface ComposeInit {
    mode: ComposeMode;
    accountId: ID | null;
    sourceMessageId?: ID;
    draftId?: ID;
    to?: string[];
    cc?: string[];
    bcc?: string[];
    subject?: string;
    html?: string;
    attachments?: File[];
}

export type ComposeState = 'normal' | 'minimized' | 'maximized';

export interface ComposeWindowModel {
    key: number;
    init: ComposeInit;
    state: ComposeState;
}

interface UiState {
    toasts: Toast[];
    compose: ComposeWindowModel[];
    sidebarOpen: boolean; // desktop: expanded; mobile: drawer open
    helpOpen: boolean;
    category: Category; // inbox tab (Principal / Promociones / Social)
    replyRequest: { mode: 'reply' | 'reply_all' | 'forward'; nonce: number } | null; // asked by shortcuts

    toast: (text: string, options?: { kind?: Toast['kind']; action?: Toast['action']; duration?: number }) => number;
    dismissToast: (id: number) => void;
    openCompose: (init: ComposeInit) => number;
    setComposeState: (key: number, state: ComposeState) => void;
    closeCompose: (key: number) => void;
    setSidebarOpen: (open: boolean) => void;
    setHelpOpen: (open: boolean) => void;
    setCategory: (category: Category) => void;
    requestReply: (mode: 'reply' | 'reply_all' | 'forward') => void;
}

let toastSeq = 0;
let composeSeq = 0;

export const MAX_COMPOSE_WINDOWS = 3;

export const useUi = create<UiState>()((set, get) => ({
    toasts: [],
    compose: [],
    sidebarOpen: typeof window === 'undefined' ? true : window.innerWidth >= 1024,
    helpOpen: false,
    category: 'primary',
    replyRequest: null,

    toast: (text, options = {}) => {
        const id = ++toastSeq;
        const kind = options.kind ?? 'info';
        const duration = options.duration ?? (kind === 'error' ? 7000 : options.action ? 6000 : 4000);
        set((s) => ({ toasts: [...s.toasts.slice(-3), { id, text, kind, action: options.action, duration }] }));
        return id;
    },
    dismissToast: (id) => set((s) => ({ toasts: s.toasts.filter((t) => t.id !== id) })),

    openCompose: (init) => {
        const current = get().compose;
        // Never drop a window with unsent text: past the limit, ask to close one first.
        if (current.length >= MAX_COMPOSE_WINDOWS) {
            get().toast('Cierra alguna ventana de redacción antes de abrir otra.', { kind: 'error' });
            return current[current.length - 1].key;
        }
        const key = ++composeSeq;
        set({
            compose: [
                ...current.map((w) => (w.state === 'maximized' ? { ...w, state: 'normal' as const } : w)),
                { key, init, state: 'normal' },
            ],
        });
        return key;
    },
    setComposeState: (key, state) =>
        set((s) => ({
            compose: s.compose.map((w) => {
                if (w.key === key) return { ...w, state };
                // only one maximized window at a time
                return state === 'maximized' && w.state === 'maximized' ? { ...w, state: 'normal' } : w;
            }),
        })),
    closeCompose: (key) => set((s) => ({ compose: s.compose.filter((w) => w.key !== key) })),
    setSidebarOpen: (open) => set({ sidebarOpen: open }),
    setHelpOpen: (open) => set({ helpOpen: open }),
    setCategory: (category) => set({ category }),
    requestReply: (mode) => set({ replyRequest: { mode, nonce: Date.now() } }),
}));
