import { router } from '@inertiajs/react';
import {
    Download,
    FileText,
    MoreHorizontal,
    Plus,
    RefreshCw,
    Send,
} from 'lucide-react';
import { useState } from 'react';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { Spinner } from '@/components/ui/spinner';
import { TemplateDialog } from '@/components/whatsapp/template-dialog';
import { renderTemplate } from '@/components/whatsapp/template-preview';
import { TemplateStatusBadge } from '@/components/whatsapp/template-status-badge';
import { useTranslation } from '@/hooks/use-translation';
import { formatDateTime } from '@/lib/format';
import {
    destroy as destroyTemplate,
    importMethod as importTemplates,
    submit as submitTemplate,
    submitAll,
    sync as syncTemplate,
} from '@/routes/whatsapp/templates';
import type { WhatsAppTemplate } from '@/types';

/**
 * Templates (UC-W2): the list, with Meta's verdict on each, and the
 * editor. Rejected ones show Meta's reason inline, where the fix is.
 */
export function TemplatesCard({
    templates,
    variables,
    sample,
    usedTemplateIds,
    accountId,
}: {
    templates: WhatsAppTemplate[];
    variables: string[];
    sample: Record<string, string>;
    /** Templates the auto-confirmation or an automation uses: deleting one warns. */
    usedTemplateIds: number[];
    /** The number new templates are created on. */
    accountId: number;
}) {
    const { t } = useTranslation();
    const [editing, setEditing] = useState<WhatsAppTemplate | null>(null);
    const [open, setOpen] = useState(false);
    const [deleting, setDeleting] = useState<WhatsAppTemplate | null>(null);

    const [importing, setImporting] = useState(false);
    const [sendingAll, setSendingAll] = useState(false);
    const drafts = templates.filter((tpl) => tpl.status === 'draft').length;

    const importFromMeta = () =>
        router.post(
            importTemplates().url,
            { whatsapp_account_id: accountId },
            {
                preserveScroll: true,
                onStart: () => setImporting(true),
                onFinish: () => setImporting(false),
            },
        );

    const edit = (template: WhatsAppTemplate | null) => {
        setEditing(template);
        setOpen(true);
    };

    return (
        <Card>
            <CardHeader>
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 flex-1 basis-72 space-y-1.5">
                        <CardTitle className="flex items-center gap-2">
                            <FileText className="size-5 text-muted-foreground" />
                            {t('Templates')}
                        </CardTitle>
                        <CardDescription>
                            {t(
                                'Meta-approved messages your number may start a conversation with. The ready-made automations use the ones below.',
                            )}
                        </CardDescription>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={importing}
                            title={t(
                                'Bring in templates Meta has already approved',
                            )}
                            onClick={importFromMeta}
                        >
                            {importing ? (
                                <Spinner className="size-4" />
                            ) : (
                                <Download className="size-4" />
                            )}
                            {t('Import from Meta')}
                        </Button>
                        {drafts > 0 && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => setSendingAll(true)}
                            >
                                <Send className="size-4" />
                                {t('Send drafts to Meta')} ({drafts})
                            </Button>
                        )}
                        <Button
                            type="button"
                            size="sm"
                            onClick={() => edit(null)}
                        >
                            <Plus className="size-4" />
                            {t('New template')}
                        </Button>
                    </div>
                </div>
            </CardHeader>
            <CardContent className="p-0">
                {templates.length === 0 ? (
                    <Empty className="border-0 py-10">
                        <EmptyHeader>
                            <EmptyMedia variant="icon">
                                <FileText />
                            </EmptyMedia>
                            <EmptyTitle>{t('No template yet')}</EmptyTitle>
                            <EmptyDescription>
                                {t(
                                    'Write the message a customer receives when an order arrives.',
                                )}
                            </EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                ) : (
                    <ul className="divide-y">
                        {templates.map((template) => (
                            <li
                                key={template.id}
                                className="flex gap-4 px-6 py-4"
                            >
                                <div className="min-w-0 flex-1 space-y-1.5">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <button
                                            type="button"
                                            className="truncate text-left text-sm font-semibold hover:underline"
                                            onClick={() => edit(template)}
                                        >
                                            {template.name}
                                        </button>
                                        <span className="text-xs text-muted-foreground uppercase">
                                            {template.language}
                                        </span>
                                        <TemplateStatusBadge
                                            status={template.status}
                                        />
                                        {usedTemplateIds.includes(
                                            template.id,
                                        ) && (
                                            <span className="text-xs text-muted-foreground">
                                                · {t('in use')}
                                            </span>
                                        )}
                                    </div>
                                    <p
                                        className="line-clamp-2 text-sm text-muted-foreground"
                                        dir={
                                            template.language === 'ar'
                                                ? 'rtl'
                                                : 'ltr'
                                        }
                                    >
                                        {renderTemplate(template.body, sample)}
                                    </p>
                                    {template.status === 'rejected' &&
                                        template.rejection_reason && (
                                            <p className="text-xs text-destructive">
                                                {t('Meta: :reason', {
                                                    reason: template.rejection_reason,
                                                })}
                                            </p>
                                        )}
                                    {template.status === 'pending' &&
                                        template.submitted_at && (
                                            <p className="text-xs text-muted-foreground">
                                                {t('Submitted :time', {
                                                    time: formatDateTime(
                                                        template.submitted_at,
                                                    ),
                                                })}
                                            </p>
                                        )}
                                </div>
                                <div className="flex shrink-0 items-start gap-1">
                                    {template.status !== 'draft' && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            title={t(
                                                'Ask Meta for the current status',
                                            )}
                                            onClick={() =>
                                                router.post(
                                                    syncTemplate(template.id)
                                                        .url,
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <RefreshCw className="size-4" />
                                            {t('Check status')}
                                        </Button>
                                    )}
                                    {(template.status === 'draft' ||
                                        template.status === 'rejected') && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                router.post(
                                                    submitTemplate(template.id)
                                                        .url,
                                                    {},
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <Send className="size-4" />
                                            {template.status === 'rejected'
                                                ? t('Resubmit')
                                                : t('Submit')}
                                        </Button>
                                    )}
                                    <DropdownMenu>
                                        <DropdownMenuTrigger asChild>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                aria-label={t('More actions')}
                                            >
                                                <MoreHorizontal className="size-4" />
                                            </Button>
                                        </DropdownMenuTrigger>
                                        <DropdownMenuContent align="end">
                                            <DropdownMenuItem
                                                onSelect={() => edit(template)}
                                            >
                                                {t('Edit')}
                                            </DropdownMenuItem>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem
                                                variant="destructive"
                                                onSelect={() =>
                                                    setDeleting(template)
                                                }
                                            >
                                                {t('Delete')}
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>

            <TemplateDialog
                open={open}
                onOpenChange={setOpen}
                template={editing}
                variables={variables}
                sample={sample}
                accountId={accountId}
            />

            <AlertDialog open={sendingAll} onOpenChange={setSendingAll}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('Send :count drafts to Meta?', {
                                count: drafts,
                            })}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t(
                                'Read them first: while Meta reviews a template you cannot change it. No customer receives anything.',
                            )}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>{t('Cancel')}</AlertDialogCancel>
                        <AlertDialogAction
                            onClick={() =>
                                router.post(
                                    submitAll().url,
                                    { whatsapp_account_id: accountId },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            {t('Send to Meta')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <AlertDialog
                open={deleting !== null}
                onOpenChange={(o) => !o && setDeleting(null)}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('Delete ":name"?', {
                                name: deleting?.name ?? '',
                            })}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {deleting && usedTemplateIds.includes(deleting.id)
                                ? t(
                                      'Auto-confirmation or an automation uses this template and will stop sending until you pick another.',
                                  )
                                : t(
                                      'It is removed from Meta too. Messages already sent are not affected.',
                                  )}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>{t('Keep')}</AlertDialogCancel>
                        <AlertDialogAction
                            className="bg-destructive text-white hover:bg-destructive/90"
                            onClick={() => {
                                if (deleting) {
                                    router.delete(
                                        destroyTemplate(deleting.id).url,
                                        { preserveScroll: true },
                                    );
                                }

                                setDeleting(null);
                            }}
                        >
                            {t('Delete')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </Card>
    );
}
