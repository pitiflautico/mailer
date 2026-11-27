import { useEffect } from 'react';
import { X } from 'lucide-react';
import { SHORTCUT_HELP } from '@/lib/shortcuts';
import { useUi } from '@/store/ui';

export function ShortcutsHelp() {
    const open = useUi((s) => s.helpOpen);
    const setOpen = useUi((s) => s.setHelpOpen);

    useEffect(() => {
        if (!open) return;
        const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setOpen(false);
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [open, setOpen]);

    if (!open) return null;
    const sections = [...new Set(SHORTCUT_HELP.map((s) => s.section))];

    return (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-black/40 p-4" onMouseDown={() => setOpen(false)}>
            <div role="dialog" aria-modal="true" aria-label="Atajos de teclado" className="max-h-full w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-6 shadow-xl" onMouseDown={(e) => e.stopPropagation()}>
                <div className="mb-4 flex items-center justify-between">
                    <h2 className="text-lg">Atajos de teclado</h2>
                    <button type="button" aria-label="Cerrar" className="rounded-full p-2 hover:bg-black/8" onClick={() => setOpen(false)}>
                        <X size={18} aria-hidden="true" />
                    </button>
                </div>
                <div className="grid gap-6 sm:grid-cols-2">
                    {sections.map((section) => (
                        <div key={section}>
                            <h3 className="mb-2 text-xs font-medium tracking-wide text-ink-muted uppercase">{section}</h3>
                            <dl className="space-y-1.5 text-sm">
                                {SHORTCUT_HELP.filter((s) => s.section === section).map((s) => (
                                    <div key={s.keys} className="flex items-center justify-between gap-3">
                                        <dt>{s.label}</dt>
                                        <dd>
                                            <kbd className="rounded border border-gray-300 bg-gray-50 px-1.5 py-0.5 font-mono text-xs">{s.keys}</kbd>
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
}
