import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { escapeHtml } from '@/lib/compose';

/**
 * Sandbox flags for message bodies. NEVER `allow-scripts`.
 *
 * `allow-same-origin` (without scripts, so it cannot be abused) is what lets
 * the parent read the document height to auto-size the frame; an opaque-origin
 * frame would need a script inside to report it. Remove it to get the strictest
 * sandbox: the frame then falls back to a fixed, scrollable height.
 */
export const FRAME_SANDBOX = 'allow-same-origin allow-popups allow-popups-to-escape-sandbox';
const FALLBACK_HEIGHT = 480;

const BASE_CSS = `
html,body{margin:0;padding:0}
body{display:flow-root;font:14px/1.5 Roboto,Arial,sans-serif;color:#1f1f1f;word-wrap:break-word;overflow-wrap:anywhere}
img{max-width:100%;height:auto}
table{max-width:100%}
blockquote{margin:0 0 0 .8ex;border-left:1px solid #ccc;padding-left:1ex;color:#444}
pre{white-space:pre-wrap;font:inherit}
a{color:#0b57d0}`;

/** Document for the iframe. The CSP is a second wall: no scripts, and remote images only when allowed. */
export function buildSrcDoc(html: string | null, text: string | null, allowRemoteImages: boolean): string {
    const body = html ?? `<pre>${escapeHtml(text ?? '')}</pre>`;
    const img = allowRemoteImages ? 'img-src data: http: https:' : 'img-src data:';
    const csp = `default-src 'none'; style-src 'unsafe-inline'; ${img}; font-src data:`;
    return `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${csp}"><base target="_blank"><style>${BASE_CSS}</style></head><body>${body}</body></html>`;
}

export function MessageFrame({ html, text, allowRemoteImages, title }: { html: string | null; text: string | null; allowRemoteImages: boolean; title: string }) {
    const ref = useRef<HTMLIFrameElement>(null);
    const [height, setHeight] = useState(120);
    const srcDoc = useMemo(() => buildSrcDoc(html, text, allowRemoteImages), [html, text, allowRemoteImages]);

    const measure = useCallback(() => {
        try {
            const doc = ref.current?.contentDocument;
            if (!doc?.body) throw new Error('opaque origin');
            setHeight(Math.max(40, Math.ceil(doc.body.getBoundingClientRect().height)));
        } catch {
            setHeight(FALLBACK_HEIGHT);
        }
    }, []);

    const observer = useRef<ResizeObserver | null>(null);
    useEffect(() => () => observer.current?.disconnect(), []);

    // Measure after every load and whenever the body resizes (images, fonts).
    const onLoad = useCallback(() => {
        measure();
        try {
            const body = ref.current?.contentDocument?.body;
            if (body && typeof ResizeObserver !== 'undefined') {
                observer.current?.disconnect();
                observer.current = new ResizeObserver(measure);
                observer.current.observe(body);
            }
        } catch {
            // opaque origin: nothing to observe
        }
    }, [measure]);

    return <iframe ref={ref} onLoad={onLoad} title={title} sandbox={FRAME_SANDBOX} srcDoc={srcDoc} referrerPolicy="no-referrer" className="block w-full border-0" style={{ height }} />;
}
