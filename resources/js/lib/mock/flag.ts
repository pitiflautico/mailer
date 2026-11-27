const KEY = 'mailcore.mock';

/**
 * `?mock=1` turns the in-browser backend on for this tab (sessionStorage);
 * `?mock=0` turns it off again.
 */
export function isMockEnabled(): boolean {
    try {
        const param = new URLSearchParams(window.location.search).get('mock');
        if (param === '1') window.sessionStorage.setItem(KEY, '1');
        else if (param === '0') window.sessionStorage.removeItem(KEY);
        return window.sessionStorage.getItem(KEY) === '1';
    } catch {
        return false;
    }
}
