import { useEffect, useRef } from 'react';

export type ShortcutCommand =
    | 'compose'
    | 'next'
    | 'prev'
    | 'open'
    | 'back'
    | 'archive'
    | 'trash'
    | 'spam'
    | 'star'
    | 'reply'
    | 'replyAll'
    | 'forward'
    | 'select'
    | 'search'
    | 'help'
    | 'escape'
    | 'markUnread';

const KEYS: Record<string, ShortcutCommand> = {
    c: 'compose',
    j: 'next',
    k: 'prev',
    o: 'open',
    Enter: 'open',
    u: 'back',
    e: 'archive',
    '#': 'trash',
    '!': 'spam',
    s: 'star',
    r: 'reply',
    a: 'replyAll',
    f: 'forward',
    x: 'select',
    '/': 'search',
    '?': 'help',
    Escape: 'escape',
    I: 'markUnread', // shift + i
};

/** True when keystrokes belong to a text field / editor and must not trigger shortcuts. */
export function isTypingTarget(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) return false;
    if (target.isContentEditable) return true;
    const tag = target.tagName;
    if (tag === 'TEXTAREA' || tag === 'SELECT') return true;
    if (tag === 'INPUT') {
        const type = (target as HTMLInputElement).type;
        return !['checkbox', 'radio', 'button', 'submit', 'reset'].includes(type);
    }
    return target.closest('[contenteditable="true"], [role="textbox"]') !== null;
}

/** Map a keydown to a command, or null if it should be ignored (typing, modifiers, dialogs...). */
export function shortcutFor(event: KeyboardEvent): ShortcutCommand | null {
    if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey || event.isComposing) return null;
    const command = KEYS[event.key];
    if (!command) return null;
    // Escape must also work from inputs (e.g. leave the search box).
    if (command === 'escape') return command;
    if (isTypingTarget(event.target)) return null;
    // Enter on a focused button/link is a native click, not "open".
    if (event.key === 'Enter' && event.target instanceof HTMLElement && event.target.closest('button, a, summary, [role="button"]')) return null;
    return command;
}

export function useShortcuts(handler: (command: ShortcutCommand, event: KeyboardEvent) => void): void {
    const ref = useRef(handler);
    ref.current = handler;
    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent) => {
            const command = shortcutFor(event);
            if (command) ref.current(command, event);
        };
        document.addEventListener('keydown', onKeyDown);
        return () => document.removeEventListener('keydown', onKeyDown);
    }, []);
}

export const SHORTCUT_HELP: { keys: string; label: string; section: string }[] = [
    { keys: 'c', label: 'Redactar', section: 'General' },
    { keys: '/', label: 'Buscar', section: 'General' },
    { keys: '?', label: 'Mostrar atajos', section: 'General' },
    { keys: 'Ctrl/⌘ + Enter', label: 'Enviar (al redactar)', section: 'General' },
    { keys: 'j / k', label: 'Siguiente / anterior conversación', section: 'Lista' },
    { keys: 'o  ·  Enter', label: 'Abrir conversación', section: 'Lista' },
    { keys: 'x', label: 'Seleccionar conversación', section: 'Lista' },
    { keys: 'u', label: 'Volver a la lista', section: 'Lista' },
    { keys: 'e', label: 'Archivar', section: 'Acciones' },
    { keys: '#', label: 'Eliminar', section: 'Acciones' },
    { keys: '!', label: 'Marcar como spam', section: 'Acciones' },
    { keys: 's', label: 'Destacar / quitar destacado', section: 'Acciones' },
    { keys: 'Shift + i', label: 'Marcar como no leído', section: 'Acciones' },
    { keys: 'r', label: 'Responder', section: 'Hilo' },
    { keys: 'a', label: 'Responder a todos', section: 'Hilo' },
    { keys: 'f', label: 'Reenviar', section: 'Hilo' },
];
