/**
 * Whether a navigation item should be shown as active for the current page URL.
 * Ignores query strings and hashes, and treats nested paths as active
 * (e.g. /devices/provision activates /devices).
 */
export function isActiveUrl(currentUrl: string, target: string): boolean {
    const path = currentUrl.split('?')[0].split('#')[0].replace(/\/+$/, '') || '/';
    const base = target.split('?')[0].split('#')[0].replace(/\/+$/, '') || '/';

    if (base === '/') {
        return path === '/';
    }

    return path === base || path.startsWith(`${base}/`);
}
