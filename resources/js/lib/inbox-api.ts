import { call } from '@/lib/messages-api';
import {
    bot,
    feed,
    markUnread as markUnreadRoute,
    send,
    templates,
    thread,
} from '@/routes/inbox';
import { fetch as fetchMediaRoute } from '@/routes/inbox/media';
import { send as sendTemplateRoute } from '@/routes/inbox/templates';
import type {
    InboxFeed,
    InboxMessage,
    InboxState,
    InboxTemplate,
    InboxThread,
} from '@/types/inbox';

/** Thin XHR client of the inbox, on the same rules as the team's messages. */

export type InboxQuestion = {
    chat: number | null;
    after: number;
    since: string | null;
    search: string;
    unread: boolean;
    limit: number;
};

export function fetchInbox(
    question: InboxQuestion,
    signal?: AbortSignal,
): Promise<InboxFeed> {
    const { chat, after, since, search, unread, limit } = question;

    return call<InboxFeed>(
        feed.url({
            query: {
                limit,
                ...(search ? { search } : {}),
                ...(unread ? { unread: 1 } : {}),
                ...(chat
                    ? { chat, after, seen: 1, ...(since ? { since } : {}) }
                    : {}),
            },
        }),
        { signal },
    );
}

export function fetchChat(
    id: number,
    before?: number,
    signal?: AbortSignal,
): Promise<InboxThread> {
    return call<InboxThread>(
        thread.url(id, { query: before ? { before } : {} }),
        { signal },
    );
}

type Sent = InboxState & { message: InboxMessage };

/** `key` names this message: sent again after a cut, it leaves once. */
export function sendToCustomer(
    id: number,
    key: string,
    body: string,
    file: File | null,
): Promise<Sent> {
    const form = new FormData();
    form.append('key', key);

    if (body) {
        form.append('body', body);
    }

    if (file) {
        form.append('image', file, file.name);
    }

    return call<Sent>(send.url(id), { body: form });
}

export function fetchTemplates(
    id: number,
    signal?: AbortSignal,
): Promise<{ order: string | null; templates: InboxTemplate[] }> {
    return call(templates.url(id), { signal });
}

export function sendTemplate(
    id: number,
    key: string,
    templateId: number,
): Promise<Sent> {
    return call<Sent>(sendTemplateRoute.url(id), {
        body: { key, template_id: templateId },
    });
}

export function setBot(id: number, paused: boolean): Promise<InboxState> {
    return call<InboxState>(bot.url(id), { body: { paused } });
}

export function markUnread(id: number): Promise<{ unread: number }> {
    return call(markUnreadRoute.url(id), { body: {} });
}

export function refetchMedia(id: number): Promise<{ message: InboxMessage }> {
    return call(fetchMediaRoute.url(id), { body: {} });
}
