import { createInertiaApp } from '@inertiajs/react';
import type { ComponentType } from 'react';
import { createRoot } from 'react-dom/client';
import { isMockEnabled } from '@/lib/mock/flag';

// Persist `?mock=1` for this tab before the first render (see lib/mock).
isMockEnabled();

createInertiaApp({
    title: (title) => (title ? `${title} - PiT` : 'PiT'),
    resolve: (name) => {
        const pages = import.meta.glob('./Pages/**/*.tsx', { eager: true });
        const page = pages[`./Pages/${name}.tsx`];
        if (!page) {
            throw new Error(`Inertia page not found: ${name}`);
        }
        return page as { default: ComponentType };
    },
    setup({ el, App, props }) {
        createRoot(el).render(<App {...props} />);
    },
});
