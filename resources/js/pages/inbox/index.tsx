import { Head, Link, usePage } from '@inertiajs/react';
import { Inbox as InboxIcon, WifiOff } from 'lucide-react';
import Heading from '@/components/heading';
import { ChatList } from '@/components/inbox/chat-list';
import { ChatPane } from '@/components/inbox/chat-pane';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { useFillHeight } from '@/hooks/use-fill-height';
import { useInbox } from '@/hooks/use-inbox';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import { index as inboxIndex } from '@/routes/inbox';
import { index as whatsappIndex } from '@/routes/whatsapp';
import type { PageProps } from '@/types';
import type { InboxChat, InboxLimits } from '@/types/inbox';

type Props = {
    chats: InboxChat[];
    has_more: boolean;
    /** How many WhatsApp numbers the business has linked. */
    numbers: number;
    managesWhatsapp: boolean;
    limits: InboxLimits;
    openChat: number | null;
};

/** The customers' WhatsApp chats, read and answered by the team. */
export default function InboxPage(props: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('Inbox')} />
            {/* A link to another chat starts the board afresh. */}
            <Board key={props.openChat ?? 'none'} {...props} />
        </>
    );
}

function Board({
    chats,
    has_more,
    numbers,
    managesWhatsapp,
    limits,
    openChat,
}: Props) {
    const { t } = useTranslation();
    const { auth } = usePage<PageProps>().props;
    const inbox = useInbox({
        initial: chats,
        initialHasMore: has_more,
        pageSize: limits.page,
        openChat,
    });
    const frame = useFillHeight();

    const { open } = inbox;
    const untouched =
        inbox.chats.length === 0 &&
        !inbox.filter.search &&
        !inbox.filter.unread;

    return (
        <div
            ref={frame}
            className={cn(
                'flex h-[calc(100dvh-3rem)] flex-col gap-4 p-4',
                // On a phone an open chat takes the whole screen.
                open && 'max-md:gap-0 max-md:p-0',
            )}
        >
            <div className={cn('flex-none', open && 'max-md:hidden')}>
                <Heading
                    className="mb-0"
                    title={t('Inbox')}
                    description={t(
                        'Read and answer what customers write to your WhatsApp number.',
                    )}
                />
            </div>

            {inbox.offline && (
                <p
                    role="status"
                    className={cn(
                        'flex flex-none items-center gap-2 rounded-lg border border-warning/40 bg-warning/10 px-3 py-2 text-sm font-medium text-warning-text',
                        open && 'max-md:rounded-none max-md:border-x-0',
                    )}
                >
                    <WifiOff className="size-4 flex-none" />
                    {t(inbox.offline)}
                </p>
            )}

            <div
                className={cn(
                    'flex min-h-0 flex-1 overflow-hidden rounded-xl border bg-card shadow-xs',
                    open && 'max-md:rounded-none max-md:border-0',
                )}
            >
                {numbers === 0 && untouched ? (
                    <Empty className="m-auto">
                        <EmptyHeader>
                            <EmptyMedia variant="icon">
                                <InboxIcon />
                            </EmptyMedia>
                            <EmptyTitle>
                                {t('No WhatsApp number yet')}
                            </EmptyTitle>
                            <EmptyDescription>
                                {managesWhatsapp
                                    ? t(
                                          'Link your WhatsApp Business number and customers’ messages arrive here.',
                                      )
                                    : t(
                                          'Customers’ messages arrive here once an admin links a WhatsApp Business number.',
                                      )}
                            </EmptyDescription>
                        </EmptyHeader>
                        {managesWhatsapp && (
                            <EmptyContent>
                                <Button asChild>
                                    <Link href={whatsappIndex()}>
                                        {t('Link a number')}
                                    </Link>
                                </Button>
                            </EmptyContent>
                        )}
                    </Empty>
                ) : (
                    <>
                        <aside
                            aria-label={t('Conversations')}
                            className={cn(
                                'flex w-full min-w-0 flex-col md:w-[320px] md:flex-none md:border-r lg:w-[340px]',
                                open && 'max-md:hidden',
                            )}
                        >
                            <ChatList
                                chats={inbox.chats}
                                activeId={open?.id ?? null}
                                unreadOnly={inbox.filter.unread}
                                loading={inbox.listLoading}
                                hasMore={inbox.hasMore}
                                severalNumbers={numbers > 1}
                                onSearch={inbox.setSearch}
                                onUnreadOnly={inbox.setUnreadOnly}
                                onMore={inbox.showMore}
                                onOpen={inbox.show}
                            />
                        </aside>

                        <div
                            className={cn(
                                'min-w-0 flex-1 flex-col',
                                open ? 'flex' : 'hidden md:flex',
                            )}
                        >
                            {open ? (
                                <ChatPane
                                    key={open.id}
                                    open={open}
                                    pending={inbox.pending}
                                    limits={limits}
                                    isAdmin={
                                        auth.user?.role === 'admin' ||
                                        auth.user?.role === 'account_manager'
                                    }
                                    onBack={inbox.close}
                                    onReload={inbox.reload}
                                    onLoadOlder={inbox.loadOlder}
                                    onSend={inbox.send}
                                    onRetry={inbox.retry}
                                    onDiscard={inbox.discard}
                                    onSettle={inbox.settle}
                                    onBot={inbox.setBot}
                                    onMarkUnread={inbox.markUnread}
                                    onRefetchMedia={inbox.refetchMedia}
                                />
                            ) : (
                                <Empty className="m-auto">
                                    <EmptyHeader>
                                        <EmptyMedia variant="icon">
                                            <InboxIcon />
                                        </EmptyMedia>
                                        <EmptyTitle>
                                            {untouched
                                                ? t('Nothing to answer yet')
                                                : t('Choose a conversation')}
                                        </EmptyTitle>
                                        <EmptyDescription>
                                            {untouched
                                                ? t(
                                                      'When a customer writes to your WhatsApp number, the chat appears on the left.',
                                                  )
                                                : t(
                                                      'Pick a customer on the left to read and answer.',
                                                  )}
                                        </EmptyDescription>
                                    </EmptyHeader>
                                </Empty>
                            )}
                        </div>
                    </>
                )}
            </div>
        </div>
    );
}

InboxPage.layout = {
    breadcrumbs: [
        { title: 'Dashboard', href: dashboard() },
        { title: 'Inbox', href: inboxIndex() },
    ],
};
