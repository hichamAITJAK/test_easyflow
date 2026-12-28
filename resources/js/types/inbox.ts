import type { OrderConfirmationStatus, OrderDeliveryStatus } from './order';
import type { WhatsAppMessageStatus } from './whatsapp';

/** A customer's WhatsApp chat in the list. */
export type InboxChat = {
    id: number;
    /** From their order, else the name they gave themselves on WhatsApp. */
    name: string | null;
    phone: string;
    /** The business's number they write to. */
    number: string | null;
    unread: number;
    last_message_at: string | null;
    preview: {
        direction: 'in' | 'out';
        type: string;
        body: string | null;
        failed: boolean;
    } | null;
};

export type InboxMedia = {
    state: 'pending' | 'ready' | 'failed';
    url: string | null;
    mime: string | null;
    size: number | null;
    name: string | null;
};

export type InboxMessage = {
    id: number;
    direction: 'in' | 'out';
    type: string;
    body: string | null;
    status: WhatsAppMessageStatus;
    error: string | null;
    created_at: string;
    /** The person who wrote it, when a person did. */
    author: string | null;
    source: 'customer' | 'person' | 'campaign' | 'bot';
    media: InboxMedia | null;
    reply_to: {
        id: number;
        direction: 'in' | 'out';
        type: string;
        body: string | null;
    } | null;
};

export type InboxOrder = {
    id: number;
    reference: string;
    total: number;
    city: string | null;
    confirmation_status: OrderConfirmationStatus;
    delivery_status: OrderDeliveryStatus | null;
};

/** The open chat, apart from its messages. */
export type InboxState = {
    chat: InboxChat;
    /** Free text is possible until then; null when it no longer is. */
    window_until: string | null;
    /** Why nobody can write from this number, already worded. */
    blocked: string | null;
    bot_paused: boolean;
    orders: InboxOrder[];
};

export type InboxThread = InboxState & {
    messages: InboxMessage[];
    has_more: boolean;
    first_unread_id: number | null;
    unread: number;
    now: string;
};

export type InboxFeed = {
    chats: InboxChat[];
    has_more: boolean;
    thread: (InboxState & { messages: InboxMessage[] }) | null;
    unread: number;
    now: string;
};

export type InboxTemplate = {
    id: number;
    name: string;
    language: string;
    category: 'utility' | 'marketing';
    body: string;
    buttons: string[];
};

export type InboxLimits = {
    imageBytes: number;
    imageSide: number;
    length: number;
    caption: number;
    page: number;
};

/** A message on its way, or one that did not leave. */
export type InboxPending = {
    key: string;
    body: string;
    file: File | null;
    preview: string | null;
    status: 'sending' | 'failed';
    error: string | null;
};
