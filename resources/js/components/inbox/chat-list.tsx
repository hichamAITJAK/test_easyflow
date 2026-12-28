import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { CustomerAvatar } from '@/components/inbox/customer-avatar';
import { kindLabel, messageKind } from '@/components/inbox/message-kind';
import { listTime } from '@/components/messages/chat-time';
import { PILL_TABS_LIST, PILL_TABS_TRIGGER } from '@/components/pill-tabs';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useDebouncedValue } from '@/hooks/use-debounced-value';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { InboxChat } from '@/types/inbox';

/** The left pane: search, all or unread, and the chats, newest first. */
export function ChatList({
    chats,
    activeId,
    unreadOnly,
    loading,
    hasMore,
    severalNumbers,
    onSearch,
    onUnreadOnly,
    onMore,
    onOpen,
}: {
    chats: InboxChat[];
    activeId: number | null;
    unreadOnly: boolean;
    loading: boolean;
    hasMore: boolean;
    /** Say which of the business's numbers a customer writes to. */
    severalNumbers: boolean;
    onSearch: (search: string) => void;
    onUnreadOnly: (unread: boolean) => void;
    onMore: () => void;
    onOpen: (id: number) => void;
}) {
    const { t, locale } = useTranslation();
    const [query, setQuery] = useState('');
    const debounced = useDebouncedValue(query, 300);

    useEffect(() => {
        onSearch(debounced);
    }, [debounced, onSearch]);

    return (
        <div className="flex min-h-0 flex-1 flex-col">
            <div className="flex flex-none flex-col gap-2.5 border-b p-3">
                <div className="relative">
                    <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        type="search"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        placeholder={t('Name, phone or order')}
                        aria-label={t('Search customers')}
                        autoComplete="off"
                        className="h-10 pl-9"
                    />
                </div>
                <Tabs
                    value={unreadOnly ? 'unread' : 'all'}
                    onValueChange={(value) => onUnreadOnly(value === 'unread')}
                >
                    <TabsList className={PILL_TABS_LIST}>
                        <TabsTrigger value="all" className={PILL_TABS_TRIGGER}>
                            {t('All')}
                        </TabsTrigger>
                        <TabsTrigger
                            value="unread"
                            className={PILL_TABS_TRIGGER}
                        >
                            {t('Unread')}
                        </TabsTrigger>
                    </TabsList>
                </Tabs>
            </div>

            <div
                className="min-h-0 flex-1 overflow-y-auto p-1.5"
                aria-busy={loading}
            >
                {loading && chats.length === 0 ? (
                    <ListSkeleton />
                ) : chats.length === 0 ? (
                    <p className="px-4 py-10 text-center text-sm text-muted-foreground">
                        {query.trim()
                            ? t('Nothing matches “:query”.', {
                                  query: query.trim(),
                              })
                            : unreadOnly
                              ? t('Everything is read.')
                              : t('No customer has written yet.')}
                    </p>
                ) : (
                    <ul className="flex flex-col gap-0.5">
                        {chats.map((chat) => (
                            <li key={chat.id}>
                                <Row
                                    chat={chat}
                                    active={chat.id === activeId}
                                    showNumber={severalNumbers}
                                    time={
                                        chat.last_message_at
                                            ? listTime(
                                                  chat.last_message_at,
                                                  locale,
                                                  t,
                                              )
                                            : ''
                                    }
                                    onOpen={() => onOpen(chat.id)}
                                />
                            </li>
                        ))}
                    </ul>
                )}

                {hasMore && chats.length > 0 && (
                    <Button
                        variant="ghost"
                        className="mt-1 w-full"
                        disabled={loading}
                        onClick={onMore}
                    >
                        {loading && <Spinner />}
                        {t('Show older chats')}
                    </Button>
                )}
            </div>
        </div>
    );
}

function Row({
    chat,
    active,
    showNumber,
    time,
    onOpen,
}: {
    chat: InboxChat;
    active: boolean;
    showNumber: boolean;
    time: string;
    onOpen: () => void;
}) {
    const { t } = useTranslation();
    const { preview, unread } = chat;
    const Icon = preview ? messageKind(preview.type)?.icon : null;

    return (
        <button
            type="button"
            onClick={onOpen}
            aria-current={active ? 'true' : undefined}
            className={cn(
                'flex w-full items-start gap-3 rounded-lg p-2.5 text-left outline-none hover:bg-muted focus-visible:ring-3 focus-visible:ring-ring/50',
                active && 'bg-accent hover:bg-accent',
            )}
        >
            <CustomerAvatar name={chat.name} />

            <span className="min-w-0 flex-1">
                <span className="flex items-baseline gap-2">
                    <span
                        dir="auto"
                        className="min-w-0 flex-1 truncate text-left text-sm font-semibold tabular-nums"
                    >
                        {chat.name ?? chat.phone}
                    </span>
                    <span className="flex-none text-xs text-muted-foreground tabular-nums">
                        {time}
                    </span>
                </span>

                <span className="mt-0.5 flex items-center gap-2">
                    <span
                        className={cn(
                            'flex min-w-0 flex-1 items-center gap-1 text-[13px] text-muted-foreground',
                            unread > 0 && 'font-semibold text-foreground',
                            preview?.failed && 'text-destructive-text',
                        )}
                    >
                        {preview && Icon && (
                            <Icon className="size-3.5 flex-none" aria-hidden />
                        )}
                        {preview && (
                            <span className="truncate" dir="auto">
                                {preview.direction === 'out' && `${t('Us')}: `}
                                {preview.body ?? t(kindLabel(preview.type))}
                            </span>
                        )}
                    </span>
                    {unread > 0 && (
                        <span className="flex h-5 min-w-5 flex-none items-center justify-center rounded-full bg-primary px-1.5 text-[11px] font-bold text-primary-foreground tabular-nums">
                            {unread > 99 ? '99+' : unread}
                            <span className="sr-only">
                                {' '}
                                {t('unread messages')}
                            </span>
                        </span>
                    )}
                </span>

                {showNumber && chat.number && (
                    <span className="mt-0.5 block truncate text-xs text-muted-foreground tabular-nums">
                        {t('Writes to :number', { number: chat.number })}
                    </span>
                )}
            </span>
        </button>
    );
}

function ListSkeleton() {
    return (
        <div className="flex flex-col gap-0.5" aria-hidden>
            {Array.from({ length: 6 }, (_, index) => (
                <div key={index} className="flex gap-3 p-2.5">
                    <Skeleton className="size-10 flex-none rounded-full" />
                    <div className="flex-1 space-y-2 py-1">
                        <Skeleton className="h-3.5 w-3/5" />
                        <Skeleton className="h-3 w-4/5" />
                    </div>
                </div>
            ))}
        </div>
    );
}
