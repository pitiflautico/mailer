import { useEffect, useRef, useState, type ButtonHTMLAttributes, type CSSProperties, type ReactNode } from 'react';
import { labelColor } from '@/lib/actions';

export const focusRing = 'focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent';

/** Material Symbols Outlined glyph (the icon font is loaded in webmail.blade.php). */
export function Icon({ name, size = 24, fill = false, className = '', style }: { name: string; size?: number; fill?: boolean; className?: string; style?: CSSProperties }) {
    return (
        <span aria-hidden="true" className={`material-symbols-outlined ${fill ? 'icon-fill' : ''} ${className}`} style={{ fontSize: size, width: size, height: size, ...style }}>
            {name}
        </span>
    );
}

interface IconButtonProps extends Omit<ButtonHTMLAttributes<HTMLButtonElement>, 'children'> {
    icon: string;
    label: string;
    iconSize?: number;
    active?: boolean;
    fill?: boolean;
}

/** Round icon button with a required accessible name (also used as tooltip). */
export function IconButton({ icon, label, iconSize = 20, active, fill, className = '', type = 'button', ...rest }: IconButtonProps) {
    return (
        <button
            type={type}
            aria-label={label}
            title={label}
            className={`inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-[#444746] hover:bg-black/8 disabled:cursor-not-allowed disabled:opacity-40 disabled:hover:bg-transparent ${active ? 'bg-black/8' : ''} ${focusRing} ${className}`}
            {...rest}
        >
            <Icon name={icon} size={iconSize} fill={fill} />
        </button>
    );
}

/** Deterministic Material-ish color from any string (email, name). */
export function colorFor(seed: string): string {
    return labelColor(seed.toLowerCase());
}

export function Avatar({ name, color, size = 32 }: { name: string; color?: string | null; size?: number }) {
    const initial = (name.trim()[0] ?? '?').toUpperCase();
    return (
        <span
            aria-hidden="true"
            className="inline-flex shrink-0 items-center justify-center rounded-full font-medium text-white select-none"
            style={{ width: size, height: size, background: color ?? colorFor(name), fontSize: size * 0.45 }}
        >
            {initial}
        </span>
    );
}

export function LabelChip({ name }: { name: string }) {
    const color = labelColor(name);
    return (
        <span className="inline-flex max-w-40 shrink-0 items-center whitespace-nowrap rounded-[4px] px-1.5 text-[11px] leading-[18px] font-medium" style={{ background: `${color}26`, color }}>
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
                    className={`thin-scroll absolute top-full z-50 mt-1 max-h-80 min-w-52 overflow-y-auto rounded-lg bg-white py-2 text-sm shadow-[0_2px_6px_2px_rgba(60,64,67,.15),0_1px_2px_0_rgba(60,64,67,.3)] ${align === 'right' ? 'right-0' : 'left-0'}`}
                >
                    {children(() => setOpen(false))}
                </div>
            )}
        </div>
    );
}

export function MenuItem({ children, onClick, disabled, checked }: { children: ReactNode; onClick: () => void; disabled?: boolean; checked?: boolean }) {
    return (
        <button type="button" role="menuitem" disabled={disabled} onClick={onClick} className={`flex w-full items-center gap-2 px-4 py-1.5 text-left hover:bg-row-hover disabled:opacity-40 ${focusRing}`}>
            <span className="flex-1 truncate">{children}</span>
            {checked && <Icon name="check" size={18} />}
        </button>
    );
}
