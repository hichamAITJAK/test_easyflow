import { Check, CheckCheck, Reply } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { WhatsAppTemplateButton } from '@/types';

/** WhatsApp's own marks, and our variables. */
const MARKS =
    /\{\{\s*([a-z_]+)\s*\}\}|\*(\S[^*\n]*)\*|_(\S(?:\{\{[^}]*\}\}|[^_\n])*)_(?!\w)|~(\S[^~\n]*)~/g;

/**
 * Text as WhatsApp shows it: *bold*, _italic_ and ~struck~, with
 * {{variables}} filled in. An unknown variable stays visible so the
 * author notices the typo.
 */
function formatMessage(
    text: string,
    values: Record<string, string>,
    highlight: boolean,
): ReactNode[] {
    const nodes: ReactNode[] = [];
    let last = 0;

    for (const match of text.matchAll(MARKS)) {
        const [whole, variable, bold, italic, struck] = match;
        const key = match.index;
        nodes.push(text.slice(last, key));
        last = key + whole.length;

        if (variable) {
            nodes.push(
                highlight && variable in values ? (
                    <span
                        key={key}
                        className="rounded-xs bg-[#027eb5]/12 px-0.5 dark:bg-[#53bdeb]/20"
                    >
                        {values[variable]}
                    </span>
                ) : (
                    (values[variable] ?? whole)
                ),
            );
        } else if (bold) {
            nodes.push(
                <strong key={key}>
                    {formatMessage(bold, values, highlight)}
                </strong>,
            );
        } else if (italic) {
            nodes.push(
                <em key={key}>{formatMessage(italic, values, highlight)}</em>,
            );
        } else {
            nodes.push(
                <s key={key}>{formatMessage(struck, values, highlight)}</s>,
            );
        }
    }

    nodes.push(text.slice(last));

    return nodes;
}

type MessageProps = {
    headerText?: string | null;
    body: string;
    footer?: string | null;
    buttons?: WhatsAppTemplateButton[] | null;
    values: Record<string, string>;
    rtl?: boolean;
    /** Tint what the order fills in. */
    highlight?: boolean;
};

/** The chat wallpaper behind a bubble. */
export const CHAT_BACKGROUND =
    'bg-[#efe7dd] bg-[radial-gradient(rgba(0,0,0,0.035)_1px,transparent_1px)] bg-size-[12px_12px] dark:bg-[#0b141a]';

/**
 * One message as the customer sees it: header, body, footer and quick
 * replies.
 */
export function MessageBubble({
    headerText,
    body,
    footer,
    buttons,
    values,
    rtl = false,
    highlight = false,
}: MessageProps) {
    const { t } = useTranslation();
    const visibleButtons = (buttons ?? []).filter((b) => b.text.trim());

    return (
        <div
            className="max-w-[320px] overflow-hidden rounded-lg rounded-tl-none bg-white text-[14.5px] leading-[1.35] text-[#111b21] shadow-[0_1px_0.5px_rgba(11,20,26,0.13)] dark:bg-[#202c33] dark:text-[#e9edef]"
            dir={rtl ? 'rtl' : 'ltr'}
        >
            <div className="space-y-1.5 px-3 pt-2 pb-1.5">
                {headerText?.trim() && (
                    <p className="font-semibold">
                        {formatMessage(headerText, values, highlight)}
                    </p>
                )}
                <p className="break-words whitespace-pre-wrap">
                    {body.trim()
                        ? formatMessage(body, values, highlight)
                        : t('Your message will appear here.')}
                </p>
                {footer?.trim() && (
                    <p className="text-[12.5px] text-[#667781] dark:text-[#8696a0]">
                        {formatMessage(footer, values, highlight)}
                    </p>
                )}
                <div className="flex items-center justify-end gap-1 text-[11px] text-[#667781] dark:text-[#8696a0]">
                    <span>10:24</span>
                    <CheckCheck
                        className="size-3.5 text-[#53bdeb]"
                        aria-hidden
                    />
                </div>
            </div>
            {visibleButtons.length > 0 && (
                <div className="divide-y divide-black/8 border-t border-black/8 dark:divide-white/10 dark:border-white/10">
                    {visibleButtons.slice(0, 3).map((button, index) => (
                        <div
                            key={`${button.text}-${index}`}
                            className="flex items-center justify-center gap-1.5 px-2 py-2.5 text-center font-medium text-[#027eb5] dark:text-[#53bdeb]"
                        >
                            <Reply className="size-3.5 shrink-0" aria-hidden />
                            {button.text}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

/** The live preview of an editor (PRD 13.4), with sample data. */
export function TemplatePreview({
    className,
    ...message
}: MessageProps & { className?: string }) {
    const { t } = useTranslation();

    return (
        <div
            className={cn('rounded-xl p-4', CHAT_BACKGROUND, className)}
            role="group"
            aria-label={t('Message preview')}
        >
            <MessageBubble {...message} />
            <p className="mt-2 flex items-center gap-1 text-[11px] text-[#54656f] dark:text-[#8696a0]">
                <Check className="size-3" aria-hidden />
                {t('Preview with sample data')}
            </p>
        </div>
    );
}
