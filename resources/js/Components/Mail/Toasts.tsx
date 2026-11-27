import { useEffect } from 'react';
import { useUi, type Toast } from '@/store/ui';
import { Icon } from './ui';

function ToastItem({ toast }: { toast: Toast }) {
    const dismiss = useUi((s) => s.dismissToast);
    useEffect(() => {
        if (toast.duration === 0) return;
        const timer = setTimeout(() => dismiss(toast.id), toast.duration);
        return () => clearTimeout(timer);
    }, [toast.id, toast.duration, dismiss]);

    return (
        <div
            role={toast.kind === 'error' ? 'alert' : 'status'}
            className={`flex min-w-72 max-w-md items-center gap-4 rounded px-4 py-3 text-sm shadow-lg ${toast.kind === 'error' ? 'bg-[#b3261e] text-white' : 'bg-[#303030] text-[#e3e3e3]'}`}
        >
            <span className="flex-1">{toast.text}</span>
            {toast.action && (
                <button
                    type="button"
                    className="rounded px-2 py-1 font-medium text-[#a8c7fa] hover:bg-white/10 focus-visible:outline-2 focus-visible:outline-white"
                    onClick={() => {
                        toast.action!.run();
                        dismiss(toast.id);
                    }}
                >
                    {toast.action.label}
                </button>
            )}
            <button type="button" aria-label="Cerrar aviso" className="flex rounded-full p-1 hover:bg-white/15" onClick={() => dismiss(toast.id)}>
                <Icon name="close" size={18} />
            </button>
        </div>
    );
}

export function Toasts() {
    const toasts = useUi((s) => s.toasts);
    return (
        <div className="pointer-events-none fixed bottom-6 left-6 z-[70] flex max-w-[calc(100vw-3rem)] flex-col gap-2 [&>*]:pointer-events-auto" aria-live="polite">
            {toasts.map((t) => (
                <ToastItem key={t.id} toast={t} />
            ))}
        </div>
    );
}
