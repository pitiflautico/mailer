import { useEffect, useRef, useState, type ButtonHTMLAttributes, type ReactNode } from 'react';
import type { LucideIcon } from 'lucide-react';
import { labelColor } from '@/lib/actions';

export const focusRing = 'focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent';

interface IconButtonProps extends Omit<ButtonHTMLAttributes<HTMLButtonElement>, 'children'> {
    icon: LucideIcon;
    label: string;
    iconSize?: number;
    active?: boolean;
}

/** Round icon button with a required accessible name (also used as tooltip). */
export function IconButton({ icon: Icon, label, iconSize = 18, active, className = '', type = 'button', ...rest }: IconButtonProps) {
    return (
        <button
            type={type}
            aria-label={label}
            title={label}
            className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-ink-muted hover:bg-black/8 disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent ${active ? 'bg-black/8 text-ink' : ''} ${focusRing} ${className}`}
            {...rest}
        >
            <Icon size={iconSize} aria-hidden="true" />
        </button>
    );
}

export function Avatar({ name, color, size = 32 }: { name: string; color?: string | null; size?: number }) {
    const initial = (name.trim()[0] ?? '?').toUpperCase();
    return (
        <span
            aria-hidden="true"
            className="inline-flex shrink-0 items-center justify-center rounded-full font-medium text-white select-none"
            style={{ width: size, height: size, background: color ?? labelColor(name), fontSize: size * 0.45 }}
        >
            {initial}
        </span>
    );
}

export function LabelChip({ name, small = true }: { name: string; small?: boolean }) {
    const color = labelColor(name);
    return (
        <span
            className={`inline-flex max-w-40 items-center truncate rounded px-1.5 ${small ? 'text-[11px] leading-4' : 'text-xs leading-5'} font-medium`}
            style={{ background: `${color}22`, color }}
        >
            {name}
        </span>
    );
}

/** Dropdown anchored to a trigger. Closes on outside click / Escape. */
export function Menu({
    trigger,
    children,
    align = 'left',
    label,
}: {
    trigger: (props: { open: boolean; toggle: () => void }) => ReactNode;
    children: (close: () => void) => ReactNode;
    align?: 'left' | 'right';
    label: string;
}) {
    const [open, setOpen] = useState(false);
    const ref = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!open) return;
        const onDown = (e: MouseEvent) => {
            if (!ref.current?.contains(e.target as Node)) setOpen(false);
        };
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') setOpen(false);
        };
        document.addEventListener('mousedown', onDown);
        document.addEventListener('keydown', onKey);
        return () => {
            document.removeEventListener('mousedown', onDown);
            document.removeEventListener('keydown', onKey);
        };
    }, [open]);

    return (
        <div ref={ref} className="relative">
            {trigger({ open, toggle: () => setOpen((o) => !o) })}
            {open && (
                <div
                    role="menu"
                    aria-label={label}
                    className={`absolute top-full z-50 mt-1 min-w-52 rounded-lg bg-white py-1.5 text-sm shadow-lg ring-1 ring-black/10 ${align === 'right' ? 'right-0' : 'left-0'}`}
                >
                    {children(() => setOpen(false))}
                </div>
            )}
        </div>
    );
}

export function MenuItem({ children, onClick, disabled, checked }: { children: ReactNode; onClick: () => void; disabled?: boolean; checked?: boolean }) {
    return (
        <button
            type="button"
            role="menuitem"
            disabled={disabled}
            onClick={onClick}
            className={`flex w-full items-center gap-2 px-4 py-1.5 text-left hover:bg-row-hover disabled:opacity-40 ${focusRing}`}
        >
            <span className="flex-1 truncate">{children}</span>
            {checked && <span aria-hidden="true">✓</span>}
        </button>
    );
}
