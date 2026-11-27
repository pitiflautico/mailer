import { fireEvent, render } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { isTypingTarget, shortcutFor, useShortcuts, type ShortcutCommand } from '@/lib/shortcuts';

function Harness({ onCommand }: { onCommand: (c: ShortcutCommand) => void }) {
    useShortcuts((c) => onCommand(c));
    return (
        <div>
            <input aria-label="campo" />
            <textarea aria-label="area" />
            <div role="textbox" contentEditable suppressContentEditableWarning aria-label="editor" />
            <button>botón</button>
            <input type="checkbox" aria-label="check" />
        </div>
    );
}

describe('keyboard shortcuts', () => {
    it('fires on the page body', () => {
        const spy = vi.fn();
        render(<Harness onCommand={spy} />);
        fireEvent.keyDown(document.body, { key: 'c' });
        fireEvent.keyDown(document.body, { key: 'j' });
        fireEvent.keyDown(document.body, { key: '#' });
        fireEvent.keyDown(document.body, { key: '?' });
        expect(spy.mock.calls.map((c) => c[0])).toEqual(['compose', 'next', 'trash', 'help']);
    });

    it('does NOT fire while typing in an input, textarea or the editor', () => {
        const spy = vi.fn();
        const { getByLabelText } = render(<Harness onCommand={spy} />);
        for (const label of ['campo', 'area', 'editor']) {
            const el = getByLabelText(label);
            for (const key of ['c', 'e', '#', 'j', '/', 'x']) fireEvent.keyDown(el, { key });
        }
        expect(spy).not.toHaveBeenCalled();
    });

    it('does fire when a checkbox has focus', () => {
        const spy = vi.fn();
        const { getByLabelText } = render(<Harness onCommand={spy} />);
        fireEvent.keyDown(getByLabelText('check'), { key: 'e' });
        expect(spy).toHaveBeenCalledWith('archive');
    });

    it('ignores keys combined with Ctrl/Cmd/Alt', () => {
        const spy = vi.fn();
        render(<Harness onCommand={spy} />);
        fireEvent.keyDown(document.body, { key: 'c', ctrlKey: true });
        fireEvent.keyDown(document.body, { key: 'e', metaKey: true });
        fireEvent.keyDown(document.body, { key: 'r', altKey: true });
        expect(spy).not.toHaveBeenCalled();
    });

    it('Enter on a focused button is a native click, not "open"', () => {
        const spy = vi.fn();
        const { getByText } = render(<Harness onCommand={spy} />);
        fireEvent.keyDown(getByText('botón'), { key: 'Enter' });
        expect(spy).not.toHaveBeenCalled();
        fireEvent.keyDown(document.body, { key: 'Enter' });
        expect(spy).toHaveBeenCalledWith('open');
    });

    it('Escape works even from inputs (leave the search box)', () => {
        const spy = vi.fn();
        const { getByLabelText } = render(<Harness onCommand={spy} />);
        fireEvent.keyDown(getByLabelText('campo'), { key: 'Escape' });
        expect(spy).toHaveBeenCalledWith('escape');
    });

    it('maps every documented key', () => {
        const keys: Record<string, ShortcutCommand> = { c: 'compose', j: 'next', k: 'prev', o: 'open', u: 'back', e: 'archive', '#': 'trash', s: 'star', r: 'reply', a: 'replyAll', f: 'forward', x: 'select', '/': 'search', '?': 'help' };
        for (const [key, command] of Object.entries(keys)) {
            expect(shortcutFor(new KeyboardEvent('keydown', { key }))).toBe(command);
        }
    });

    it('isTypingTarget recognises editable elements', () => {
        const input = document.createElement('input');
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        expect(isTypingTarget(input)).toBe(true);
        expect(isTypingTarget(checkbox)).toBe(false);
        expect(isTypingTarget(document.body)).toBe(false);
    });
});
