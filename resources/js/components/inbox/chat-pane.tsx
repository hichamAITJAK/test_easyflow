import {
    ArrowLeft,
    Bot,
    BotOff,
    ChevronRight,
    ImagePlus,
    LayoutTemplate,
    MailOpen,
    MoreVertical,
    Phone,
    RefreshCw,
    WifiOff,
} from 'lucide-react';
import { useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';
import { ChatComposer } from '@/components/inbox/chat-composer';
import type { ComposerHandle } from '@/components/inbox/chat-composer';
import { ChatMessage, PendingMessage } from '@/components/inbox/chat-message';
import { CustomerAvatar } from '@/components/inbox/customer-avatar';
import { TemplateDialog } from '@/components/inbox/template-dialog';
import { clock, dayLabel, sameDay } from '@/components/messages/chat-time';
import { PhotoViewer } from '@/components/messages/photo-viewer';
import { OrderViewDialog } from '@/components/orders/order-view-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import type { OpenChat } from '@/hooks/use-inbox';
import { useTranslation } from '@/hooks/use-translation';
import {
    confirmationStatusColors,
    deliveryStatusColors,
    statusEventLabel,
} from '@/lib/order-status';
import { cn } from '@/lib/utils';
import { show as showOrder } from '@/routes/orders';
import type { Order } from '@/types';
import type {
    InboxLimits,
    InboxMessage,
    InboxOrder,
    InboxPending,
    InboxState,
} from '@/types/inbox';

/** Messages from one side within this long read as one run. */
const RUN_MS = 10 * 60_000;
/** Closer than this to the end counts as "at the end". */
const NEAR_END = 140;

/** The right pane: one customer's chat, and where the team answers. */
export function ChatPane({
    open,
    pending,
    limits,
    isAdmin,
    onBack,
    onReload,
    onLoadOlder,
    onSend,
    onRetry,
    onDiscard,
    onSettle,
    onBot,
    onMarkUnread,
    onRefetchMedia,
}: {
    open: OpenChat;
    pending: InboxPending[];
    limits: InboxLimits;
    /** Costs in the order's popup are the admin's. */
    isAdmin: boolean;
    onBack: () => void;
    onReload: () => void;
    onLoadOlder: () => void;
    onSend: (body: string, file: File | null) => void;
    onRetry: (item: InboxPending) => void;
    onDiscard: (item: InboxPending) => void;
    onSettle: (id: number, state: InboxState, message?: InboxMessage) => void;
    onBot: (id: number, paused: boolean) => Promise<void>;
    onMarkUnread: (id: number) => Promise<void>;
    onRefetchMedia: (messageId: number) => Promise<void>;
}) {
    const { t, locale } = useTranslation();
    const [choosing, setChoosing] = useState(false);
    const [photoIndex, setPhotoIndex] = useState<number | null>(null);
    const [order, setOrder] = useState<Order | null>(null);
    const [dropping, setDropping] = useState(false);

    const body = useRef<HTMLDivElement>(null);
    const composer = useRef<ComposerHandle>(null);
    /** Whether the reader is at the end, so new messages may pull them down. */
    const atEnd = useRef(true);
    const before = useRef({ height: 0, firstId: 0, lastId: 0, pending: 0 });
    const placed = useRef(false);

    const { state, messages, status } = open;
    const canType =
        status === 'ready' &&
        state !== null &&
        state.blocked === null &&
        state.window_until !== null;
    const title = state?.chat.name ?? state?.chat.phone ?? '';

    const photos = useMemo(
        () =>
            messages.filter(
                (message) =>
                    message.type === 'image' && message.media?.url != null,
            ),
        [messages],
    );

    // Where the reader is put: at the first unread message when the chat
    // opens, kept in place when older messages arrive above, and pulled
    // to the end by a new message only when already there.
    useLayoutEffect(() => {
        const element = body.current;

        if (!element || status !== 'ready') {
            return;
        }

        const firstId = messages[0]?.id ?? 0;
        const lastId = messages[messages.length - 1]?.id ?? 0;
        const was = before.current;

        if (!placed.current) {
            placed.current = true;
            const mark = element.querySelector('[data-new-messages]');

            element.scrollTop =
                mark instanceof HTMLElement
                    ? Math.max(0, mark.offsetTop - 64)
                    : element.scrollHeight;
            atEnd.current =
                element.scrollHeight -
                    element.scrollTop -
                    element.clientHeight <
                NEAR_END;
        } else if (firstId !== was.firstId && lastId === was.lastId) {
            element.scrollTop += element.scrollHeight - was.height;
        } else if (
            pending.length > was.pending ||
            (lastId !== was.lastId && atEnd.current)
        ) {
            element.scrollTop = element.scrollHeight;
            atEnd.current = true;
        }

        before.current = {
            height: element.scrollHeight,
            firstId,
            lastId,
            pending: pending.length,
        };
    }, [status, messages, pending.length]);

    // The pane changes height when a phone's keyboard opens or the
    // composer grows: someone reading the end stays at the end.
    useEffect(() => {
        const element = body.current;

        if (!element || typeof ResizeObserver === 'undefined') {
            return;
        }

        const observer = new ResizeObserver(() => {
            if (atEnd.current) {
                element.scrollTop = element.scrollHeight;
            }
        });

        observer.observe(element);

        return () => observer.disconnect();
    }, []);

    const onScroll = () => {
        const element = body.current;

        if (!element) {
            return;
        }

        atEnd.current =
            element.scrollHeight - element.scrollTop - element.clientHeight <
            NEAR_END;

        if (element.scrollTop < 80) {
            onLoadOlder();
        }
    };

    const jumpTo = (id: number) =>
        document
            .getElementById(`message-${id}`)
            ?.scrollIntoView({ block: 'center' });

    const openOrder = (id: number) => {
        fetch(showOrder.url(id), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        })
            .then((response) => (response.ok ? response.json() : null))
            .then((data: { order: Order } | null) => {
                if (data) {
                    setOrder(data.order);
                } else {
                    toast.error(t('This order cannot be opened.'));
                }
            })
            .catch(() => toast.error(t('This order cannot be opened.')));
    };

    const complain = (error: unknown) =>
        toast.error(
            t(
                error instanceof Error
                    ? error.message
                    : 'Something went wrong. Try again.',
            ),
        );

    const sameRun = (a?: InboxMessage, b?: InboxMessage) =>
        a !== undefined &&
        b !== undefined &&
        a.direction === b.direction &&
        a.source === b.source &&
        a.author === b.author &&
        sameDay(a.created_at, b.created_at) &&
        new Date(b.created_at).getTime() - new Date(a.created_at).getTime() <
            RUN_MS;

    return (
        <section
            aria-label={title || t('Chat')}
            className="relative flex min-h-0 min-w-0 flex-1 flex-col"
            onDragOver={(event) => {
                if (canType && event.dataTransfer.types.includes('Files')) {
                    event.preventDefault();
                    setDropping(true);
                }
            }}
            onDragLeave={(event) => {
                if (
                    !event.currentTarget.contains(event.relatedTarget as Node)
                ) {
                    setDropping(false);
                }
            }}
            onDrop={(event) => {
                setDropping(false);
                const file = Array.from(event.dataTransfer.files).find((item) =>
                    item.type.startsWith('image/'),
                );

                if (canType && file) {
                    event.preventDefault();
                    composer.current?.addPhoto(file);
                }
            }}
        >
            <header className="flex flex-none items-center gap-3 border-b bg-card px-3 py-2.5 sm:px-4">
                <Button
                    variant="ghost"
                    size="icon-lg"
                    onClick={onBack}
                    aria-label={t('Back to conversations')}
                    className="-ml-1 size-10 flex-none md:hidden"
                >
                    <ArrowLeft className="size-5" />
                </Button>

                {state ? (
                    <>
                        <CustomerAvatar name={state.chat.name} />
                        <div className="min-w-0 flex-1">
                            <h2
                                dir="auto"
                                className="truncate text-left text-[15px] font-semibold"
                            >
                                {title}
                            </h2>
                            <p className="truncate text-xs text-muted-foreground tabular-nums">
                                {state.chat.name && state.chat.phone}
                            </p>
                        </div>
                        {state.bot_paused && (
                            <Badge
                                variant="outline"
                                className="max-sm:hidden"
                                title={t(
                                    'Automatic answers to this customer are paused.',
                                )}
                            >
                                <BotOff />
                                {t('Bot stopped')}
                            </Badge>
                        )}
                        <Button
                            asChild
                            variant="ghost"
                            size="icon-lg"
                            className="size-10 flex-none"
                        >
                            <a
                                href={`tel:${state.chat.phone}`}
                                aria-label={t('Call')}
                            >
                                <Phone className="size-4.5" />
                            </a>
                        </Button>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant="ghost"
                                    size="icon-lg"
                                    className="-mr-1 size-10 flex-none"
                                    aria-label={t('More actions')}
                                >
                                    <MoreVertical className="size-4.5" />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align="end"
                                className="w-auto min-w-56"
                            >
                                <DropdownMenuItem
                                    onSelect={() =>
                                        onBot(open.id, !state.bot_paused)
                                            .then(() =>
                                                toast.success(
                                                    state.bot_paused
                                                        ? t(
                                                              'The bot answers this customer again.',
                                                          )
                                                        : t(
                                                              'The bot stays out of this chat for 24 hours.',
                                                          ),
                                                ),
                                            )
                                            .catch(complain)
                                    }
                                >
                                    {state.bot_paused ? <Bot /> : <BotOff />}
                                    {state.bot_paused
                                        ? t('Let the bot answer')
                                        : t('Stop the bot for 24 hours')}
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onSelect={() =>
                                        onMarkUnread(open.id).catch(complain)
                                    }
                                >
                                    <MailOpen />
                                    {t('Mark as unread')}
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </>
                ) : (
                    <>
                        <Skeleton className="size-10 flex-none rounded-full" />
                        <Skeleton className="h-4 w-40" />
                    </>
                )}
            </header>

            {state && state.orders.length > 0 && (
                <Orders orders={state.orders} onOpen={openOrder} />
            )}

            <div
                ref={body}
                onScroll={onScroll}
                onLoadCapture={() => {
                    // A photo that finishes loading must not push the
                    // newest message out of view.
                    if (atEnd.current && body.current) {
                        body.current.scrollTop = body.current.scrollHeight;
                    }
                }}
                role="log"
                aria-live="polite"
                aria-busy={status === 'loading'}
                className="relative flex min-h-0 flex-1 flex-col overflow-y-auto bg-muted/40 px-3 pt-2 pb-3 sm:px-5"
            >
                {status === 'loading' ? (
                    <PaneSkeleton />
                ) : status === 'error' ? (
                    <Empty className="m-auto">
                        <EmptyHeader>
                            <EmptyMedia variant="icon">
                                <WifiOff />
                            </EmptyMedia>
                            <EmptyTitle>
                                {t('This conversation did not load')}
                            </EmptyTitle>
                            <EmptyDescription>
                                {t('Check the network and try again.')}
                            </EmptyDescription>
                        </EmptyHeader>
                        <EmptyContent>
                            <Button variant="outline" onClick={onReload}>
                                <RefreshCw />
                                {t('Try again')}
                            </Button>
                        </EmptyContent>
                    </Empty>
                ) : (
                    <>
                        {open.loadingOlder && (
                            <div className="flex justify-center py-2">
                                <Spinner />
                            </div>
                        )}
                        {messages.map((message, index) => {
                            const previous = messages[index - 1];
                            const next = messages[index + 1];
                            const newDay =
                                !previous ||
                                !sameDay(
                                    previous.created_at,
                                    message.created_at,
                                );
                            const unreadHere =
                                open.firstUnreadId === message.id;

                            return (
                                <div key={message.id} className="flex flex-col">
                                    {newDay && (
                                        <span className="mx-auto mt-3 mb-1 rounded-full border bg-card px-2.5 py-0.5 text-xs font-medium text-muted-foreground">
                                            {dayLabel(
                                                message.created_at,
                                                locale,
                                                t,
                                            )}
                                        </span>
                                    )}
                                    {unreadHere && (
                                        <span
                                            data-new-messages
                                            className="mt-3 flex items-center gap-2.5 text-xs font-semibold text-primary before:h-px before:flex-1 before:bg-primary/25 after:h-px after:flex-1 after:bg-primary/25"
                                        >
                                            {t('New messages')}
                                        </span>
                                    )}
                                    <ChatMessage
                                        message={message}
                                        first={
                                            newDay ||
                                            unreadHere ||
                                            !sameRun(previous, message)
                                        }
                                        last={!sameRun(message, next)}
                                        onOpenPhoto={() =>
                                            setPhotoIndex(
                                                photos.findIndex(
                                                    (photo) =>
                                                        photo.id === message.id,
                                                ),
                                            )
                                        }
                                        onRefetch={() =>
                                            onRefetchMedia(message.id).catch(
                                                complain,
                                            )
                                        }
                                        onAgain={
                                            canType &&
                                            message.source === 'person' &&
                                            message.type === 'text' &&
                                            message.body
                                                ? () =>
                                                      onSend(
                                                          message.body!,
                                                          null,
                                                      )
                                                : null
                                        }
                                        onJump={jumpTo}
                                    />
                                </div>
                            );
                        })}
                        {pending.map((item) => (
                            <PendingMessage
                                key={item.key}
                                item={item}
                                onRetry={() => onRetry(item)}
                                onDiscard={() => onDiscard(item)}
                            />
                        ))}
                    </>
                )}
            </div>

            {status === 'ready' && state && canType && (
                <ChatComposer
                    ref={composer}
                    chatId={open.id}
                    limits={limits}
                    windowUntil={state.window_until!}
                    onSend={onSend}
                    onTemplate={() => setChoosing(true)}
                />
            )}

            {status === 'ready' && state && !canType && (
                <div className="flex flex-none flex-wrap items-center justify-between gap-x-4 gap-y-2.5 border-t bg-card px-4 py-3">
                    <p className="min-w-0 flex-1 basis-64 text-sm text-muted-foreground">
                        {state.blocked ??
                            t(
                                'More than 24 hours since the customer last wrote. WhatsApp now only takes an approved template.',
                            )}
                    </p>
                    {!state.blocked && (
                        <Button onClick={() => setChoosing(true)}>
                            <LayoutTemplate />
                            {t('Send a template')}
                        </Button>
                    )}
                </div>
            )}

            {dropping && (
                <div className="pointer-events-none absolute inset-2 z-10 flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-primary/50 bg-card/90 text-sm font-semibold text-primary">
                    <ImagePlus className="size-7" />
                    {t('Drop the photo to add it')}
                </div>
            )}

            <TemplateDialog
                chatId={open.id}
                open={choosing}
                onOpenChange={setChoosing}
                onSent={(next, message) => onSettle(open.id, next, message)}
            />

            <PhotoViewer
                photos={photos.map((photo) => ({
                    id: photo.id,
                    url: photo.media!.url!,
                    from:
                        photo.direction === 'in'
                            ? title
                            : (photo.author ?? t('Us')),
                    when: `${dayLabel(photo.created_at, locale, t)} ${clock(photo.created_at, locale)}`,
                }))}
                index={photoIndex}
                onIndex={setPhotoIndex}
                onClose={() => setPhotoIndex(null)}
            />

            <OrderViewDialog
                open={order !== null}
                onOpenChange={(isOpen) => !isOpen && setOrder(null)}
                order={order}
                isAdmin={isAdmin}
            />
        </section>
    );
}

/** The customer's orders, one tap away from the answer. */
function Orders({
    orders,
    onOpen,
}: {
    orders: InboxOrder[];
    onOpen: (id: number) => void;
}) {
    const { t } = useTranslation();

    return (
        <ul
            aria-label={t('Orders')}
            className="no-scrollbar flex flex-none gap-2 overflow-x-auto border-b bg-card px-3 py-2 sm:px-4"
        >
            {orders.map((order) => (
                <li key={order.id} className="flex-none">
                    <button
                        type="button"
                        onClick={() => onOpen(order.id)}
                        className="flex h-9 items-center gap-2 rounded-lg border px-2.5 text-xs outline-none hover:bg-muted focus-visible:ring-3 focus-visible:ring-ring/50"
                    >
                        <span className="font-semibold tabular-nums">
                            {order.reference}
                        </span>
                        <span className="text-muted-foreground tabular-nums">
                            {order.total.toFixed(2)} MAD
                        </span>
                        <Badge
                            className={cn(
                                order.delivery_status
                                    ? deliveryStatusColors[
                                          order.delivery_status
                                      ]
                                    : confirmationStatusColors[
                                          order.confirmation_status
                                      ],
                            )}
                        >
                            {t(
                                statusEventLabel(
                                    order.delivery_status ??
                                        order.confirmation_status,
                                ),
                            )}
                        </Badge>
                        <ChevronRight
                            className="size-3.5 text-muted-foreground"
                            aria-hidden
                        />
                    </button>
                </li>
            ))}
        </ul>
    );
}

function PaneSkeleton() {
    return (
        <div className="mt-auto flex flex-col gap-3" aria-hidden>
            <Skeleton className="h-10 w-48 rounded-2xl" />
            <Skeleton className="h-16 w-64 self-end rounded-2xl" />
            <Skeleton className="h-10 w-56 rounded-2xl" />
            <Skeleton className="h-10 w-40 self-end rounded-2xl" />
        </div>
    );
}
