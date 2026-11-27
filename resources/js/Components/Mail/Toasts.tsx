import { useEffect } from 'react';
import { X } from 'lucide-react';
import { useUi, type Toast } from '@/store/ui';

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
            className={`flex max-w-md items-center gap-4 rounded-md px-4 py-3 text-sm shadow-lg ${toast.kind === 'error' ? 'bg-red-800 text-white' : 'bg-[#323232] text-white'}`}
        >
            <span className="flex-1">{toast.text}</span>
            {toast.action && (
                <button
                    type="button"
                    className="font-medium text-[#8ab4f8] uppercase hover:underline focus-visible:outline-2 focus-visible:outline-white"
                    onClick={() => {
                        toast.action!.run();
                        dismiss(toast.id);
                    }}
                >
                    {toast.action.label}
                </button>
            )}
            <button type="button" aria-label="Cerrar aviso" className="rounded p-0.5 hover:bg-white/15" onClick={() => dismiss(toast.id)}>
                <X size={16} aria-hidden="true" />
            </button>
        </div>
    );
}

export function Toasts() {
    const toasts = useUi((s) => s.toasts);
    return (
        <div className="pointer-events-none fixed bottom-4 left-4 z-[70] flex max-w-[calc(100vw-2rem)] flex-col gap-2 [&>*]:pointer-events-auto" aria-live="polite">
            {toasts.map((t) => (
                <ToastItem key={t.id} toast={t} />
            ))}
        </div>
    );
}
