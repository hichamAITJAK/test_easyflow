import { usePage } from '@inertiajs/react';
import { useEffect, useSyncExternalStore } from 'react';
import { unread } from '@/routes/inbox';
import type { PageProps } from '@/types';

/**
 * How many customer chats wait to be read, shared between the menu and
 * the inbox. The sister of lib/messages-unread.ts.
 */

let count = 0;
const listeners = new Set<() => void>();

export function setInboxUnread(value: number): void {
    const next = Math.max(0, Math.trunc(value) || 0);

    if (next !== count) {
        count = next;
        listeners.forEach((listener) => listener());
    }
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

export function useInboxUnread(): number {
    return useSyncExternalStore(
        subscribe,
        () => count,
        () => 0,
    );
}

/** Once a minute is enough away from the inbox. */
const EVERY = 60_000;

export function useInboxUnreadSync(enabled: boolean): void {
    const shared = usePage<PageProps>().props.inboxUnread;

    useEffect(() => {
        if (enabled && typeof shared === 'number') {
            setInboxUnread(shared);
        }
    }, [enabled, shared]);

    useEffect(() => {
        if (!enabled) {
            return;
        }

        const ask = () => {
            if (document.visibilityState !== 'visible') {
                return;
            }

            fetch(unread.url(), {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                credentials: 'same-origin',
            })
                .then((response) => (response.ok ? response.json() : null))
                .then((data: { unread?: number } | null) => {
                    if (data && typeof data.unread === 'number') {
                        setInboxUnread(data.unread);
                    }
                })
                .catch(() => undefined);
        };

        const timer = window.setInterval(ask, EVERY);
        document.addEventListener('visibilitychange', ask);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', ask);
        };
    }, [enabled]);
}
