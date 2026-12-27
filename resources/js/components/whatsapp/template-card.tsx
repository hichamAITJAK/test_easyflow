import { router } from '@inertiajs/react';
import { MoreHorizontal } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Spinner } from '@/components/ui/spinner';
import {
    CHAT_BACKGROUND,
    MessageBubble,
} from '@/components/whatsapp/template-preview';
import { TemplateStatusBadge } from '@/components/whatsapp/template-status-badge';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import {
    isRtl,
    languageLabel,
    templateCategories,
} from '@/lib/whatsapp-template';
import {
    duplicate,
    pause,
    resume,
    submit,
    sync,
} from '@/routes/whatsapp/templates';
import type { WhatsAppTemplate } from '@/types';

/** One template: the message as customers see it, and what to do next. */
export function TemplateCard({
    template,
    sample,
    usedBy,
    onEdit,
    onDelete,
}: {
    template: WhatsAppTemplate;
    sample: Record<string, string>;
    /** Names of what sends it. */
    usedBy: string[];
    onEdit: () => void;
    onDelete: () => void;
}) {
    const { t, locale } = useTranslation();
    const [, copy] = useClipboard();
    const [busy, setBusy] = useState(false);
    const { status } = template;

    const post = (url: string) =>
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (errors) =>
                    toast.error(
                        errors.submit ?? t('Something went wrong. Try again.'),
                    ),
            },
        );

    const copyName = () =>
        copy(template.name).then((ok) =>
            ok ? toast.success(t('Copied')) : toast.error(t('Copy failed')),
        );

    const updated =
        template.updated_at &&
        new Date(template.updated_at).toLocaleDateString(
            locale === 'fr' ? 'fr-FR' : 'en-GB',
            { day: 'numeric', month: 'short' },
        );

    return (
        <Card className="h-full gap-0 py-0 transition-shadow duration-150 hover:shadow-md">
            <div className="flex items-center gap-2 px-3.5 pt-3 pb-2.5">
                <h3
                    className="min-w-0 flex-1 truncate font-mono text-[13px] font-semibold"
                    title={template.name}
                >
                    {template.name}
                </h3>
                <Badge
                    variant="outline"
                    className="px-1.5 font-mono text-[11px] text-muted-foreground uppercase"
                    title={languageLabel(template.language)}
                >
                    {template.language}
                </Badge>
                <TemplateStatusBadge status={status} />
            </div>

            <div
                className={cn(
                    'relative mx-2.5 max-h-100 min-h-50 flex-1 overflow-hidden rounded-lg',
                    CHAT_BACKGROUND,
                )}
            >
                {/* The space below keeps a message that fits clear of the fade. */}
                <div className="px-3 pt-3.5 pb-8">
                    <MessageBubble
                        headerText={template.header_text}
                        body={template.body}
                        footer={template.footer}
                        buttons={template.buttons}
                        values={sample}
                        rtl={isRtl(template.language)}
                    />
                </div>
                <div className="pointer-events-none absolute inset-x-0 bottom-0 h-7 bg-linear-to-t from-[#efe7dd] to-transparent dark:from-[#0b141a]" />
                <button
                    type="button"
                    className="absolute inset-0 cursor-pointer rounded-lg outline-none focus-visible:ring-3 focus-visible:ring-ring/50 focus-visible:ring-inset"
                    aria-label={t('Edit ":name"', { name: template.name })}
                    onClick={onEdit}
                />
            </div>

            <div className="space-y-2.5 px-3.5 py-3">
                {status === 'rejected' && template.rejection_reason && (
                    <p className="rounded-md bg-destructive/10 px-2.5 py-1.5 text-xs text-destructive">
                        {t('Meta: :reason', {
                            reason: template.rejection_reason,
                        })}
                    </p>
                )}
                {status === 'paused' && !template.paused_at && (
                    <p className="rounded-md bg-info/10 px-2.5 py-1.5 text-xs text-info-text">
                        {t('Meta paused it. Only Meta can resume it.')}
                    </p>
                )}

                <div className="flex min-w-0 items-center gap-1.5">
                    <Badge variant="secondary" className="shrink-0">
                        {t(templateCategories[template.category])}
                    </Badge>
                    {usedBy.length > 0 ? (
                        <Badge
                            className="block min-w-0 shrink truncate bg-primary/10 text-primary dark:text-foreground"
                            title={usedBy.join(', ')}
                        >
                            {t('Used by: :name', { name: usedBy[0] })}
                            {usedBy.length > 1 && ` +${usedBy.length - 1}`}
                        </Badge>
                    ) : (
                        <Badge
                            variant="secondary"
                            className="text-muted-foreground"
                        >
                            {t('Not used yet')}
                        </Badge>
                    )}
                </div>

                <div className="flex flex-wrap items-center justify-end gap-1.5">
                    <span className="mr-auto text-xs text-muted-foreground">
                        {updated && t('Updated :date', { date: updated })}
                    </span>
                    {(status === 'draft' || status === 'rejected') && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={busy}
                            className={cn(
                                status === 'rejected' && 'text-destructive',
                            )}
                            onClick={
                                status === 'rejected'
                                    ? onEdit
                                    : () => post(submit(template.id).url)
                            }
                        >
                            {busy && <Spinner />}
                            {status === 'rejected' ? t('Fix') : t('Submit')}
                        </Button>
                    )}
                    {status === 'pending' && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={busy}
                            title={t('Ask Meta for the current status')}
                            onClick={() => post(sync(template.id).url)}
                        >
                            {busy && <Spinner />}
                            {t('Check status')}
                        </Button>
                    )}
                    {status !== 'rejected' && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={onEdit}
                        >
                            {t('Edit')}
                        </Button>
                    )}
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                aria-label={t('More actions')}
                            >
                                <MoreHorizontal />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-auto">
                            <DropdownMenuItem
                                onSelect={() =>
                                    post(duplicate(template.id).url)
                                }
                            >
                                {t('Duplicate')}
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={copyName}>
                                {t('Copy name')}
                            </DropdownMenuItem>
                            {status !== 'draft' && status !== 'pending' && (
                                <DropdownMenuItem
                                    onSelect={() => post(sync(template.id).url)}
                                >
                                    {t('Check status')}
                                </DropdownMenuItem>
                            )}
                            {status === 'approved' && (
                                <DropdownMenuItem
                                    onSelect={() =>
                                        post(pause(template.id).url)
                                    }
                                >
                                    {t('Pause sending')}
                                </DropdownMenuItem>
                            )}
                            {status === 'paused' && template.paused_at && (
                                <DropdownMenuItem
                                    onSelect={() =>
                                        post(resume(template.id).url)
                                    }
                                >
                                    {t('Resume')}
                                </DropdownMenuItem>
                            )}
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                variant="destructive"
                                onSelect={onDelete}
                            >
                                {t('Delete')}
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </div>
        </Card>
    );
}
