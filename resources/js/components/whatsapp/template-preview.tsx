import { Check, CheckCheck } from 'lucide-react';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { WhatsAppTemplateButton } from '@/types';

/**
 * Fills {{variable}} placeholders with sample values; an unknown
 * variable stays visible so the author notices the typo.
 */
export function renderTemplate(
    text: string,
    values: Record<string, string>,
): string {
    return text.replace(/\{\{\s*([a-z_]+)\s*\}\}/g, (match, name: string) =>
        name in values ? values[name] : match,
    );
}

/**
 * A WhatsApp-style bubble (PRD 13.4: live preview with sample data).
 * Mirrors what the customer sees: header, body, footer, quick replies,
 * each rendered as WhatsApp does, so wording decisions happen here and
 * not after Meta's review.
 */
export function TemplatePreview({
    headerText,
    body,
    footer,
    buttons,
    values,
    rtl = false,
    className,
}: {
    headerText?: string | null;
    body: string;
    footer?: string | null;
    buttons?: WhatsAppTemplateButton[] | null;
    values: Record<string, string>;
    rtl?: boolean;
    className?: string;
}) {
    const { t } = useTranslation();
    const visibleButtons = (buttons ?? []).filter((b) => b.text.trim());

    return (
        <div
            className={cn(
                'rounded-xl bg-[#efe7dd] p-4 dark:bg-[#0b141a]',
                className,
            )}
            style={{
                backgroundImage:
                    'radial-gradient(rgba(0,0,0,0.035) 1px, transparent 1px)',
                backgroundSize: '12px 12px',
            }}
            aria-label={t('Message preview')}
        >
            <div
                className="max-w-[320px] overflow-hidden rounded-lg rounded-tl-none bg-white text-[14.5px] leading-[1.35] text-[#111b21] shadow-[0_1px_0.5px_rgba(11,20,26,0.13)] dark:bg-[#202c33] dark:text-[#e9edef]"
                dir={rtl ? 'rtl' : 'ltr'}
            >
                <div className="space-y-1.5 px-3 pt-2 pb-1.5">
                    {headerText && headerText.trim() && (
                        <p className="font-semibold">
                            {renderTemplate(headerText, values)}
                        </p>
                    )}
                    <p className="break-words whitespace-pre-wrap">
                        {body.trim()
                            ? renderTemplate(body, values)
                            : t('Your message will appear here.')}
                    </p>
                    {footer && footer.trim() && (
                        <p className="text-[12.5px] text-[#667781] dark:text-[#8696a0]">
                            {renderTemplate(footer, values)}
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
                                className="py-2.5 text-center font-medium text-[#027eb5] dark:text-[#53bdeb]"
                            >
                                {button.text}
                            </div>
                        ))}
                    </div>
                )}
            </div>
            <p className="mt-2 flex items-center gap-1 text-[11px] text-[#54656f] dark:text-[#8696a0]">
                <Check className="size-3" aria-hidden />
                {t('Preview with sample data')}
            </p>
        </div>
    );
}
