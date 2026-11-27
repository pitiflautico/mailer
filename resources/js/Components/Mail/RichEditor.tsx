import { useEffect, useRef, useState, type ClipboardEvent, type DragEvent } from 'react';
import { Icon, focusRing } from './ui';

/**
 * Light rich-text editor on top of contentEditable + document.execCommand.
 *
 * Why not a library: the needs are bold/italic/lists/links, and the mature
 * options (TipTap/ProseMirror, Lexical, Quill) add 100-300 kB for features we
 * do not use. execCommand is formally deprecated but is implemented by every
 * browser and has no replacement for contentEditable; if it is ever removed,
 * only `format()` below has to change. Pasted content is inserted as plain text
 * so no foreign HTML gets into the message.
 */
export interface RichEditorProps {
    initialHtml: string;
    onChange: (html: string) => void;
    onFiles?: (files: File[]) => void;
    autoFocus?: boolean;
    className?: string;
    label?: string;
}

const COMMANDS: { cmd: string; icon: string; label: string; shortcut?: string }[] = [
    { cmd: 'bold', icon: 'format_bold', label: 'Negrita (Ctrl+B)' },
    { cmd: 'italic', icon: 'format_italic', label: 'Cursiva (Ctrl+I)' },
    { cmd: 'underline', icon: 'format_underlined', label: 'Subrayado (Ctrl+U)' },
    { cmd: 'insertUnorderedList', icon: 'format_list_bulleted', label: 'Lista con viñetas' },
    { cmd: 'insertOrderedList', icon: 'format_list_numbered', label: 'Lista numerada' },
    { cmd: 'removeFormat', icon: 'format_clear', label: 'Quitar formato' },
];

export function RichEditor({ initialHtml, onChange, onFiles, autoFocus, className = '', label = 'Cuerpo del mensaje' }: RichEditorProps) {
    const ref = useRef<HTMLDivElement>(null);
    const savedRange = useRef<Range | null>(null);
    const [linkOpen, setLinkOpen] = useState(false);
    const [url, setUrl] = useState('https://');

    // Uncontrolled: set the initial content once so the caret never jumps.
    useEffect(() => {
        if (!ref.current) return;
        ref.current.innerHTML = initialHtml;
        if (autoFocus) {
            ref.current.focus();
            const sel = window.getSelection();
            sel?.selectAllChildren(ref.current);
            sel?.collapseToStart();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const emit = () => onChange(ref.current?.innerHTML ?? '');

    const format = (cmd: string, value?: string) => {
        ref.current?.focus();
        document.execCommand(cmd, false, value);
        emit();
    };

    const openLink = () => {
        const sel = window.getSelection();
        savedRange.current = sel && sel.rangeCount > 0 ? sel.getRangeAt(0).cloneRange() : null;
        setLinkOpen(true);
    };

    const applyLink = () => {
        setLinkOpen(false);
        const href = url.trim();
        if (!/^(https?:|mailto:)/i.test(href)) return;
        ref.current?.focus();
        const sel = window.getSelection();
        if (savedRange.current) {
            sel?.removeAllRanges();
            sel?.addRange(savedRange.current);
        }
        if (sel && sel.isCollapsed) document.execCommand('insertHTML', false, `<a href="${href.replace(/"/g, '&quot;')}">${href.replace(/</g, '&lt;')}</a>`);
        else document.execCommand('createLink', false, href);
        setUrl('https://');
        emit();
    };

    const onPaste = (e: ClipboardEvent<HTMLDivElement>) => {
        const files = Array.from(e.clipboardData.files);
        if (files.length > 0 && onFiles) {
            e.preventDefault();
            onFiles(files);
            return;
        }
        e.preventDefault();
        document.execCommand('insertText', false, e.clipboardData.getData('text/plain'));
        emit();
    };

    const onDrop = (e: DragEvent<HTMLDivElement>) => {
        if (e.dataTransfer.files.length > 0 && onFiles) {
            e.preventDefault();
            onFiles(Array.from(e.dataTransfer.files));
        }
    };

    return (
        <div className={`flex min-h-0 flex-col ${className}`}>
            <div
                ref={ref}
                role="textbox"
                aria-multiline="true"
                aria-label={label}
                contentEditable
                suppressContentEditableWarning
                data-placeholder=""
                onInput={emit}
                onPaste={onPaste}
                onDrop={onDrop}
                spellCheck
                className="thin-scroll min-h-32 flex-1 overflow-y-auto px-4 py-2 text-sm leading-relaxed outline-none [&_a]:text-accent [&_a]:underline [&_blockquote]:ml-[.8ex] [&_blockquote]:border-l [&_blockquote]:border-gray-300 [&_blockquote]:pl-[1ex] [&_ol]:ml-6 [&_ol]:list-decimal [&_ul]:ml-6 [&_ul]:list-disc"
            />
            <div role="toolbar" aria-label="Formato del texto" className="flex shrink-0 items-center gap-0.5 px-2 text-[#444746]">
                {COMMANDS.map((c) => (
                    <button
                        key={c.cmd}
                        type="button"
                        aria-label={c.label}
                        title={c.label}
                        onMouseDown={(e) => e.preventDefault() /* keep the selection */}
                        onClick={() => format(c.cmd)}
                        className={`flex h-8 w-8 items-center justify-center rounded hover:bg-black/8 ${focusRing}`}
                    >
                        <Icon name={c.icon} size={20} />
                    </button>
                ))}
                <button type="button" aria-label="Insertar enlace" title="Insertar enlace" onMouseDown={(e) => e.preventDefault()} onClick={openLink} className={`flex h-8 w-8 items-center justify-center rounded hover:bg-black/8 ${focusRing}`}>
                    <Icon name="link" size={20} />
                </button>
                {linkOpen && (
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            applyLink();
                        }}
                        className="ml-2 flex items-center gap-1"
                    >
                        <input autoFocus aria-label="Dirección del enlace" value={url} onChange={(e) => setUrl(e.target.value)} className="h-8 w-48 rounded border border-[#747775] px-2 text-sm outline-none focus:border-accent" />
                        <button type="submit" className="h-8 rounded px-2 text-sm font-medium text-accent hover:bg-accent-soft">Aplicar</button>
                        <button type="button" onClick={() => setLinkOpen(false)} className="h-8 rounded px-2 text-sm hover:bg-black/8">Cancelar</button>
                    </form>
                )}
            </div>
        </div>
    );
}
