import { useSyncExternalStore } from 'react';

/** Subscribe to a CSS media query. Defaults to `true` where matchMedia is unavailable (tests). */
export function useMediaQuery(query: string): boolean {
    return useSyncExternalStore(
        (notify) => {
            if (typeof window === 'undefined' || !window.matchMedia) return () => {};
            const mql = window.matchMedia(query);
            mql.addEventListener('change', notify);
            return () => mql.removeEventListener('change', notify);
        },
        () => (typeof window !== 'undefined' && window.matchMedia ? window.matchMedia(query).matches : true),
        () => true,
    );
}

export const useIsDesktop = () => useMediaQuery('(min-width: 768px)');
