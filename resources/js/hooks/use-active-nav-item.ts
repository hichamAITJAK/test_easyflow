import { useCurrentUrl } from '@/hooks/use-current-url';
import { toUrl } from '@/lib/utils';
import type { NavItem } from '@/types';

/**
 * A nav item stays lit on its own sub-pages ("/stores" on
 * "/stores/create"), so a merchant deep in a flow can still see which
 * section they're in.
 *
 * Nested siblings are the exception: "/customers/blacklist" is its own
 * nav item, so "/customers" must not also light up there. Whenever a
 * more specific item exists for the current URL, only that one wins.
 */
export function useActiveNavItem(items: NavItem[]): (item: NavItem) => boolean {
    const { isCurrentUrl, isCurrentOrParentUrl } = useCurrentUrl();

    return (item) => {
        if (isCurrentUrl(item.href)) {
            return true;
        }

        if (!isCurrentOrParentUrl(item.href)) {
            return false;
        }

        const href = toUrl(item.href);

        return !items.some((other) => {
            const otherHref = toUrl(other.href);

            return (
                otherHref !== href &&
                otherHref.startsWith(`${href}/`) &&
                isCurrentOrParentUrl(other.href)
            );
        });
    };
}
