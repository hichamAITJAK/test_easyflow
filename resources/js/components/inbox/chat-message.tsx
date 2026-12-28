import {
    AlertCircle,
    Bot,
    Check,
    CheckCheck,
    Clock,
    Download,
    FileText,
    RefreshCw,
} from 'lucide-react';
import { useState } from 'react';
import { kindLabel, messageKind } from '@/components/inbox/message-kind';
import { clock } from '@/components/messages/chat-time';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { InboxMedia, InboxMessage, InboxPending } from '@/types/inbox';

/** WhatsApp's own colours, as on an order's history. */
const OURS =
    'rounded-br-sm bg-[#d9fdd3] text-[#111b21] dark:bg-[#005c4b] dark:text-[#e9edef]';
const THEIRS = 'rounded-bl-sm border bg-card text-card-foreground';
const BUBBLE =
    'max-w-[85%] min-w-0 rounded-2xl px-3 py-2 text-sm sm:max-w-[70%]';

/** One message: the customer's on the left, ours on the right. */
export function ChatMessage({
    message,
    first,
    last,
    onOpenPhoto,
    onRefetch,
    onAgain,
    onJump,
}: {
    message: InboxMessage;
    /** First and last of a run by the same side. */
    first: boolean;
    last: boolean;
    onOpenPhoto: () => void;
    onRefetch: () => Promise<unknown>;
    /** Send a text that did not leave once more; null when it cannot be. */
    onAgain: (() => void) | null;
    onJump: (id: number) => void;
}) {
    const { t, locale } = useTranslation();
    const ours = message.direction === 'out';
    const failed = message.status === 'failed';
    const sticker = message.type === 'sticker' && message.media?.url;

    return (
        <div
            id={`message-${message.id}`}
            className={cn(
                'flex flex-col',
                ours ? 'items-end' : 'items-start',
                first ? 'mt-3' : 'mt-1',
            )}
        >
            <div
                className={cn(
                    !sticker && BUBBLE,
                    !sticker && (ours ? OURS : THEIRS),
                )}
            >
                {message.reply_to && (
                    <button
                        type="button"
                        onClick={() => onJump(message.reply_to!.id)}
                        className="mb-1.5 block w-full min-w-0 rounded-lg bg-foreground/6 px-2.5 py-1.5 text-left text-xs outline-none focus-visible:ring-3 focus-visible:ring-ring/50"
                    >
                        <span className="block font-semibold">
                            {message.reply_to.direction === 'out'
                                ? t('Our message')
                                : t('Customer')}
                        </span>
                        <span
                            className="line-clamp-2 break-words opacity-80"
                            dir="auto"
                        >
                            {message.reply_to.body ??
                                t(kindLabel(message.reply_to.type))}
                        </span>
                    </button>
                )}

                {message.media && (
                    <Media
                        media={message.media}
                        type={message.type}
                        onOpenPhoto={onOpenPhoto}
                        onRefetch={onRefetch}
                    />
                )}

                {message.body ? (
                    <p
                        dir="auto"
                        className={cn(
                            'break-words whitespace-pre-wrap',
                            message.media && 'mt-1.5',
                            message.type === 'reaction' && 'text-2xl',
                        )}
                    >
                        <Linked text={message.body} />
                    </p>
                ) : (
                    !message.media && <Wordless type={message.type} />
                )}
            </div>

            {(last || failed) && (
                <p
                    className={cn(
                        'mt-1 flex max-w-[85%] flex-wrap items-center gap-x-1.5 px-1 text-xs text-muted-foreground',
                        ours && 'justify-end',
                    )}
                >
                    {ours && message.source !== 'person' && (
                        <span className="flex items-center gap-1">
                            <Bot className="size-3.5" aria-hidden />
                            {message.source === 'campaign'
                                ? t('Campaign')
                                : t('Automatic')}
                        </span>
                    )}
                    {ours && message.author && <span>{message.author}</span>}
                    <span className="tabular-nums">
                        {clock(message.created_at, locale)}
                    </span>
                    {ours && <Ticks status={message.status} />}
                    {failed && message.error && (
                        <span className="basis-full text-right text-destructive-text">
                            {message.error}
                        </span>
                    )}
                    {failed && onAgain && (
                        <Button
                            variant="link"
                            size="sm"
                            className="h-auto p-0 text-xs"
                            onClick={onAgain}
                        >
                            {t('Send again')}
                        </Button>
                    )}
                </p>
            )}
        </div>
    );
}

/** Where our message stands, as WhatsApp shows it. */
function Ticks({ status }: { status: InboxMessage['status'] }) {
    const { t } = useTranslation();

    if (status === 'failed') {
        return (
            <span className="flex items-center gap-1 font-medium text-destructive-text">
                <AlertCircle className="size-3.5" aria-hidden />
                {t('Not sent')}
            </span>
        );
    }

    const [Icon, label] =
        status === 'read'
            ? ([CheckCheck, 'Read by the customer'] as const)
            : status === 'delivered'
              ? ([CheckCheck, 'Received by the customer'] as const)
              : status === 'sent'
                ? ([Check, 'Message sent'] as const)
                : ([Clock, 'On its way'] as const);

    return (
        <span title={t(label)}>
            <Icon
                className={cn(
                    'size-4',
                    status === 'read' && 'text-sky-600 dark:text-sky-400',
                )}
                aria-hidden
            />
            <span className="sr-only">{t(label)}</span>
        </span>
    );
}

function Wordless({ type }: { type: string }) {
    const { t } = useTranslation();
    const Icon = messageKind(type)?.icon;

    return (
        <p className="flex items-center gap-1.5 opacity-80">
            {Icon && <Icon className="size-4 flex-none" aria-hidden />}
            {t(kindLabel(type))}
        </p>
    );
}

function Media({
    media,
    type,
    onOpenPhoto,
    onRefetch,
}: {
    media: InboxMedia;
    type: string;
    onOpenPhoto: () => void;
    onRefetch: () => Promise<unknown>;
}) {
    const { t } = useTranslation();
    // This browser cannot show or play it: offer the file instead.
    const [unplayable, setUnplayable] = useState(false);
    const [asking, setAsking] = useState(false);
    const label = t(kindLabel(type));

    if (!media.url) {
        const Icon = messageKind(type)?.icon ?? FileText;

        return (
            <div className="flex min-h-9 flex-wrap items-center gap-x-2 gap-y-1">
                {media.state === 'pending' ? (
                    <Spinner className="flex-none" />
                ) : (
                    <Icon className="size-4 flex-none" aria-hidden />
                )}
                <span>
                    {media.state === 'pending'
                        ? t(':kind on its way from WhatsApp…', { kind: label })
                        : t(':kind did not arrive.', { kind: label })}
                </span>
                {media.state === 'failed' && (
                    <Button
                        variant="outline"
                        size="sm"
                        disabled={asking}
                        onClick={() => {
                            setAsking(true);
                            onRefetch().finally(() => setAsking(false));
                        }}
                    >
                        <RefreshCw />
                        {t('Try again')}
                    </Button>
                )}
            </div>
        );
    }

    const kind = media.mime?.split('/')[0];

    if (!unplayable && kind === 'image') {
        return type === 'sticker' ? (
            <img
                src={media.url}
                alt={label}
                onError={() => setUnplayable(true)}
                className="size-32 object-contain"
            />
        ) : (
            <button
                type="button"
                onClick={onOpenPhoto}
                aria-label={t('Open photo')}
                className="block overflow-hidden rounded-lg outline-none focus-visible:ring-3 focus-visible:ring-ring/50"
            >
                <img
                    src={media.url}
                    alt={label}
                    onError={() => setUnplayable(true)}
                    className="max-h-72 min-h-16 w-auto max-w-full object-cover"
                />
            </button>
        );
    }

    if (!unplayable && kind === 'audio') {
        return (
            <audio
                controls
                preload="metadata"
                src={media.url}
                aria-label={label}
                onError={() => setUnplayable(true)}
                className="h-11 w-64 max-w-full"
            />
        );
    }

    if (!unplayable && kind === 'video') {
        return (
            <video
                controls
                playsInline
                preload="metadata"
                src={media.url}
                aria-label={label}
                onError={() => setUnplayable(true)}
                className="max-h-80 w-full rounded-lg bg-black"
            />
        );
    }

    return (
        <a
            href={`${media.url}?download=1`}
            download
            className="flex min-h-10 items-center gap-2.5 rounded-lg outline-none focus-visible:ring-3 focus-visible:ring-ring/50"
        >
            <FileText className="size-5 flex-none" aria-hidden />
            <span className="min-w-0 flex-1">
                <span className="block truncate font-medium underline underline-offset-2">
                    {media.name ?? label}
                </span>
                {media.size !== null && (
                    <span className="block text-xs tabular-nums opacity-75">
                        {media.size < 1024 * 1024
                            ? `${Math.max(1, Math.round(media.size / 1024))} KB`
                            : `${(media.size / 1024 / 1024).toFixed(1)} MB`}
                    </span>
                )}
            </span>
            <Download className="size-4 flex-none" aria-hidden />
        </a>
    );
}

/** Customers send map links and product links: make them open. */
function Linked({ text }: { text: string }) {
    return text.split(/(https?:\/\/[^\s<>"']+)/u).map((part, index) =>
        index % 2 === 1 ? (
            <a
                key={index}
                href={part}
                target="_blank"
                rel="noreferrer noopener"
                className="break-all underline underline-offset-2"
            >
                {part}
            </a>
        ) : (
            part
        ),
    );
}

/** A message still leaving, or one the server did not get. */
export function PendingMessage({
    item,
    onRetry,
    onDiscard,
}: {
    item: InboxPending;
    onRetry: () => void;
    onDiscard: () => void;
}) {
    const { t } = useTranslation();

    return (
        <div className="mt-1 flex flex-col items-end">
            <div
                className={cn(
                    BUBBLE,
                    OURS,
                    item.status === 'sending' && 'opacity-70',
                )}
            >
                {item.preview && (
                    <img
                        src={item.preview}
                        alt={t('Photo')}
                        className="max-h-72 w-auto max-w-full rounded-lg object-cover"
                    />
                )}
                {item.body && (
                    <p
                        dir="auto"
                        className={cn(
                            'break-words whitespace-pre-wrap',
                            item.preview && 'mt-1.5',
                        )}
                    >
                        {item.body}
                    </p>
                )}
            </div>
            {item.status === 'sending' ? (
                <p className="mt-1 flex items-center gap-1.5 px-1 text-xs text-muted-foreground">
                    <Clock className="size-3.5" aria-hidden />
                    {t('Sending…')}
                </p>
            ) : (
                <div
                    role="alert"
                    className="mt-1 flex max-w-[85%] flex-wrap items-center justify-end gap-x-2 px-1 text-xs"
                >
                    <span className="font-medium text-destructive-text">
                        {t(item.error ?? 'Not sent')}
                    </span>
                    <Button
                        variant="link"
                        size="sm"
                        className="h-7 p-0 text-xs"
                        onClick={onRetry}
                    >
                        {t('Send again')}
                    </Button>
                    <Button
                        variant="link"
                        size="sm"
                        className="h-7 p-0 text-xs text-muted-foreground"
                        onClick={onDiscard}
                    >
                        {t('Remove')}
                    </Button>
                </div>
            )}
        </div>
    );
}
