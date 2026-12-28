import { useInboxUnread, useInboxUnreadSync } from '@/lib/inbox-unread';
import {
    useMessagesUnread,
    useMessagesUnreadSync,
} from '@/lib/messages-unread';
import type { NavItem } from '@/types';

/**
 * The live counts beside the menu's links: the team's messages and the
 * customers' chats, for whoever has the link.
 */
export function useNavCounts(
    items: NavItem[],
    enabled = true,
): (item: NavItem) => number {
    useMessagesUnreadSync(
        enabled &&
            items.some(
                (item) =>
                    item.badge === 'messages' || item.badge === 'messages-all',
            ),
        items.some((item) => item.badge === 'messages-all'),
    );
    useInboxUnreadSync(enabled && items.some((item) => item.badge === 'inbox'));

    const messages = useMessagesUnread();
    const inbox = useInboxUnread();

    return (item) => {
        if (!item.badge) {
            return 0;
        }

        return item.badge === 'inbox' ? inbox : messages;
    };
}
