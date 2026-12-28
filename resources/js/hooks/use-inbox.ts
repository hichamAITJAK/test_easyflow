import { useCallback, useEffect, useRef, useState } from 'react';
import {
    fetchChat,
    fetchInbox,
    markUnread as askUnread,
    refetchMedia as askMedia,
    sendToCustomer,
    setBot as askBot,
} from '@/lib/inbox-api';
import { setInboxUnread } from '@/lib/inbox-unread';
import { MessagesApiError, NO_CONNECTION } from '@/lib/messages-api';
import type {
    InboxChat,
    InboxMessage,
    InboxPending,
    InboxState,
} from '@/types/inbox';

const ACTIVE_EVERY = 5_000;
const IDLE_EVERY = 12_000;
/** Quiet rounds before slowing down. */
const IDLE_AFTER = 12;

export type OpenChat = {
    id: number;
    status: 'loading' | 'ready' | 'error';
    state: InboxState | null;
    messages: InboxMessage[];
    hasMore: boolean;
    loadingOlder: boolean;
    firstUnreadId: number | null;
};

const loadingChat = (id: number): OpenChat => ({
    id,
    status: 'loading',
    state: null,
    messages: [],
    hasMore: false,
    loadingOlder: false,
    firstUnreadId: null,
});

function merge(
    current: InboxMessage[],
    incoming: InboxMessage[],
): InboxMessage[] {
    if (incoming.length === 0) {
        return current;
    }

    const byId = new Map(current.map((message) => [message.id, message]));
    incoming.forEach((message) => byId.set(message.id, message));

    return [...byId.values()].sort((a, b) => a.id - b.id);
}

const aborted = (error: unknown): boolean =>
    error instanceof DOMException && error.name === 'AbortError';

const worded = (error: unknown): string =>
    error instanceof MessagesApiError ? error.message : NO_CONNECTION;

const newKey = (): string =>
    `${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;

/**
 * The inbox's state: the list, the open chat, what is being sent, and
 * the loop that asks the server for news.
 */
export function useInbox({
    initial,
    initialHasMore,
    pageSize,
    openChat,
}: {
    initial: InboxChat[];
    initialHasMore: boolean;
    pageSize: number;
    openChat: number | null;
}) {
    const [chats, setChats] = useState(initial);
    const [hasMore, setHasMore] = useState(initialHasMore);
    const [listLoading, setListLoading] = useState(false);
    const [offline, setOffline] = useState<string | null>(null);
    const [open, setOpen] = useState<OpenChat | null>(() =>
        openChat ? loadingChat(openChat) : null,
    );
    const [pending, setPending] = useState<Record<number, InboxPending[]>>({});
    const [filter, setFilter] = useState({
        search: '',
        unread: false,
        limit: pageSize,
    });

    /** What the loop reads without being restarted by each change. */
    const live = useRef({ open, filter });
    const since = useRef<string | null>(null);
    const quiet = useRef(0);
    const loading = useRef<AbortController | null>(null);
    const pollNow = useRef<() => void>(() => undefined);

    useEffect(() => {
        live.current = { open, filter };
    }, [open, filter]);

    const load = useCallback((id: number) => {
        loading.current?.abort();
        const controller = new AbortController();
        loading.current = controller;

        fetchChat(id, undefined, controller.signal)
            .then((data) => {
                since.current = data.now;
                quiet.current = 0;
                setInboxUnread(data.unread);
                setOpen((current) =>
                    current?.id === id
                        ? {
                              ...current,
                              status: 'ready',
                              state: data,
                              messages: data.messages,
                              hasMore: data.has_more,
                              firstUnreadId: data.first_unread_id,
                          }
                        : current,
                );
                setChats((list) =>
                    list.map((chat) =>
                        chat.id === id ? { ...chat, unread: 0 } : chat,
                    ),
                );
            })
            .catch((error: unknown) => {
                if (!aborted(error)) {
                    setOpen((current) =>
                        current?.id === id
                            ? { ...current, status: 'error' }
                            : current,
                    );
                }
            });
    }, []);

    // A link from an order or a request opens its chat.
    useEffect(() => {
        if (openChat) {
            load(openChat);
        }

        return () => loading.current?.abort();
    }, [load, openChat]);

    const show = useCallback(
        (id: number) => {
            if (live.current.open?.id === id) {
                return;
            }

            setOpen(loadingChat(id));
            load(id);
        },
        [load],
    );

    const close = useCallback(() => {
        loading.current?.abort();
        setOpen(null);
    }, []);

    const reload = useCallback(() => {
        const id = live.current.open?.id;

        if (id) {
            setOpen(loadingChat(id));
            load(id);
        }
    }, [load]);

    const loadOlder = useCallback(() => {
        const current = live.current.open;

        if (
            !current ||
            current.status !== 'ready' ||
            !current.hasMore ||
            current.loadingOlder ||
            current.messages.length === 0
        ) {
            return;
        }

        const patch = (change: (chat: OpenChat) => OpenChat) =>
            setOpen((now) => (now?.id === current.id ? change(now) : now));

        patch((chat) => ({ ...chat, loadingOlder: true }));

        fetchChat(current.id, current.messages[0].id)
            .then((data) =>
                patch((chat) => ({
                    ...chat,
                    loadingOlder: false,
                    hasMore: data.has_more,
                    messages: merge(chat.messages, data.messages),
                })),
            )
            .catch(() => patch((chat) => ({ ...chat, loadingOlder: false })));
    }, []);

    // The loop: ask for news, wait, ask again. It rests while the tab is
    // hidden and slows down when nothing has happened for a minute.
    useEffect(() => {
        let stopped = false;
        let timer = 0;
        let running: AbortController | null = null;

        const schedule = () => {
            window.clearTimeout(timer);

            if (!stopped) {
                timer = window.setTimeout(
                    run,
                    quiet.current >= IDLE_AFTER ? IDLE_EVERY : ACTIVE_EVERY,
                );
            }
        };

        const run = () => {
            if (stopped) {
                return;
            }

            if (document.visibilityState !== 'visible') {
                schedule();

                return;
            }

            const asked = live.current;
            const chat = asked.open?.status === 'ready' ? asked.open : null;

            running?.abort();
            const controller = new AbortController();
            running = controller;

            fetchInbox(
                {
                    chat: chat?.id ?? null,
                    after: chat?.messages[chat.messages.length - 1]?.id ?? 0,
                    since: since.current,
                    ...asked.filter,
                },
                controller.signal,
            )
                .then((data) => {
                    if (stopped) {
                        return;
                    }

                    setOffline(null);
                    setInboxUnread(data.unread);

                    // Skip the list when the person has since changed the
                    // search: it answers the question that was asked.
                    if (live.current.filter === asked.filter) {
                        setListLoading(false);
                        setHasMore(data.has_more);
                        // An unchanged list keeps its identity, so the
                        // page does not redraw every few seconds.
                        setChats((list) =>
                            JSON.stringify(list) === JSON.stringify(data.chats)
                                ? list
                                : data.chats,
                        );
                    }

                    const news = data.thread;

                    if (chat && news) {
                        setOpen((current) =>
                            current?.id === chat.id
                                ? {
                                      ...current,
                                      state: news,
                                      messages: merge(
                                          current.messages,
                                          news.messages,
                                      ),
                                  }
                                : current,
                        );
                    }

                    if (
                        (live.current.open?.id ?? null) === (chat?.id ?? null)
                    ) {
                        since.current = data.now;
                    }

                    quiet.current = news?.messages.length
                        ? 0
                        : quiet.current + 1;
                })
                .catch((error: unknown) => {
                    if (!stopped && !aborted(error)) {
                        setListLoading(false);
                        setOffline(worded(error));
                    }
                })
                .finally(() => {
                    // A round cut short by the next one leaves the clock
                    // to it.
                    if (running === controller) {
                        schedule();
                    }
                });
        };

        pollNow.current = () => {
            quiet.current = 0;
            window.clearTimeout(timer);
            run();
        };

        const onVisible = () => {
            if (document.visibilityState === 'visible') {
                pollNow.current();
            }
        };

        document.addEventListener('visibilitychange', onVisible);
        schedule();

        return () => {
            stopped = true;
            running?.abort();
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, []);

    const changeFilter = useCallback((change: Partial<typeof filter>) => {
        const current = live.current.filter;
        const next = { ...current, ...change };

        if (JSON.stringify(next) === JSON.stringify(current)) {
            return;
        }

        live.current = { ...live.current, filter: next };
        setFilter(next);
        setListLoading(true);
        pollNow.current();
    }, []);

    const setSearch = useCallback(
        (search: string) =>
            changeFilter({ search: search.trim(), limit: pageSize }),
        [changeFilter, pageSize],
    );

    const setUnreadOnly = useCallback(
        (unread: boolean) => changeFilter({ unread, limit: pageSize }),
        [changeFilter, pageSize],
    );

    const showMore = useCallback(
        () => changeFilter({ limit: live.current.filter.limit + pageSize }),
        [changeFilter, pageSize],
    );

    /** What the server says of a chat after one of our actions. */
    const settle = useCallback(
        (id: number, state: InboxState, message?: InboxMessage) => {
            quiet.current = 0;
            setOpen((current) =>
                current?.id === id
                    ? {
                          ...current,
                          state,
                          messages: message
                              ? merge(current.messages, [message])
                              : current.messages,
                          firstUnreadId: message ? null : current.firstUnreadId,
                      }
                    : current,
            );

            // The chat just answered goes to the top right away, unless
            // the list is filtered: the next round tells then.
            const { search, unread } = live.current.filter;

            if (message && !search && !unread) {
                setChats((list) => [
                    state.chat,
                    ...list.filter((chat) => chat.id !== id),
                ]);
            }
        },
        [],
    );

    const patchPending = useCallback(
        (id: number, change: (items: InboxPending[]) => InboxPending[]) =>
            setPending((all) => ({ ...all, [id]: change(all[id] ?? []) })),
        [],
    );

    const deliver = useCallback(
        (id: number, item: InboxPending) => {
            sendToCustomer(id, item.key, item.body, item.file)
                .then(({ message, ...state }) => {
                    if (item.preview) {
                        URL.revokeObjectURL(item.preview);
                    }

                    patchPending(id, (items) =>
                        items.filter((entry) => entry.key !== item.key),
                    );
                    settle(id, state, message);
                })
                .catch((error: unknown) =>
                    patchPending(id, (items) =>
                        items.map((entry) =>
                            entry.key === item.key
                                ? {
                                      ...entry,
                                      status: 'failed',
                                      error: worded(error),
                                  }
                                : entry,
                        ),
                    ),
                );
        },
        [patchPending, settle],
    );

    const send = useCallback(
        (body: string, file: File | null) => {
            const id = live.current.open?.id;

            if (!id) {
                return;
            }

            const item: InboxPending = {
                key: newKey(),
                body,
                file,
                preview: file ? URL.createObjectURL(file) : null,
                status: 'sending',
                error: null,
            };

            patchPending(id, (items) => [...items, item]);
            deliver(id, item);
        },
        [deliver, patchPending],
    );

    const retry = useCallback(
        (item: InboxPending) => {
            const id = live.current.open?.id;

            if (!id) {
                return;
            }

            // Same key: if the first try did leave, it is not sent again.
            const again: InboxPending = {
                ...item,
                status: 'sending',
                error: null,
            };
            patchPending(id, (items) =>
                items.map((entry) => (entry.key === item.key ? again : entry)),
            );
            deliver(id, again);
        },
        [deliver, patchPending],
    );

    const discard = useCallback(
        (item: InboxPending) => {
            const id = live.current.open?.id;

            if (item.preview) {
                URL.revokeObjectURL(item.preview);
            }

            if (id) {
                patchPending(id, (items) =>
                    items.filter((entry) => entry.key !== item.key),
                );
            }
        },
        [patchPending],
    );

    const setBot = useCallback(
        (id: number, paused: boolean) =>
            askBot(id, paused).then((state) => settle(id, state)),
        [settle],
    );

    const markUnread = useCallback(
        (id: number) => {
            // Closed first: an open chat is read again within seconds.
            close();
            live.current = { ...live.current, open: null };

            return askUnread(id).then(({ unread }) => {
                setInboxUnread(unread);
                pollNow.current();
            });
        },
        [close],
    );

    const refetchMedia = useCallback(
        (messageId: number) =>
            askMedia(messageId).then(({ message }) =>
                setOpen((current) =>
                    current?.messages.some((entry) => entry.id === message.id)
                        ? {
                              ...current,
                              messages: merge(current.messages, [message]),
                          }
                        : current,
                ),
            ),
        [],
    );

    return {
        chats,
        hasMore,
        listLoading,
        offline,
        filter,
        open,
        pending: open ? (pending[open.id] ?? []) : [],
        show,
        close,
        reload,
        loadOlder,
        setSearch,
        setUnreadOnly,
        showMore,
        send,
        retry,
        discard,
        settle,
        setBot,
        markUnread,
        refetchMedia,
    };
}
