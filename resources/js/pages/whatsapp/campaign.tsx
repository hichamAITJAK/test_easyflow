import { Head, Link, router, usePoll } from '@inertiajs/react';
import { ArrowLeft, CirclePause, Clock, Pencil } from 'lucide-react';
import {
    DataTableCard,
    DataTableCardFooter,
    DataTableCardTable,
    DataTableCardToolbar,
} from '@/components/data-table/data-table-card';
import { DataTablePaginationServer } from '@/components/data-table/data-table-pagination-server';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { CampaignActions } from '@/components/whatsapp/campaign/campaign-actions';
import { CampaignResults } from '@/components/whatsapp/campaign/campaign-results';
import { CampaignStatusBadge } from '@/components/whatsapp/campaign/campaign-status-badge';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import { formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import { formatCount } from '@/lib/whatsapp-campaign';
import {
    index as campaignsIndex,
    edit as editCampaign,
    show as showCampaign,
} from '@/routes/whatsapp/campaigns';
import type {
    Paginated,
    WhatsAppAccount,
    WhatsAppCampaign,
    WhatsAppCampaignRecipient,
} from '@/types';

const views = [
    { value: 'all', label: 'Everyone' },
    { value: 'replied', label: 'Replied' },
    { value: 'failed', label: 'Failed' },
    { value: 'opted_out', label: 'Asked to stop' },
    { value: 'pending', label: 'Waiting' },
];

const recipientStatus: Record<
    WhatsAppCampaignRecipient['status'],
    { label: string; className?: string }
> = {
    pending: { label: 'Waiting', className: 'text-muted-foreground' },
    sending: { label: 'Sending', className: 'text-muted-foreground' },
    sent: { label: 'Sent' },
    delivered: { label: 'Reached the phone' },
    read: { label: 'Read', className: 'text-info' },
    failed: { label: 'Failed', className: 'text-destructive' },
    skipped: { label: 'Skipped', className: 'text-muted-foreground' },
};

const pauseReasons: Record<string, string> = {
    user: 'Nothing is sent until you resume it.',
    number: 'The number is disconnected. Replace its token, then resume.',
    template:
        'Meta no longer approves the template. Resume once it is approved again.',
    errors: 'Meta refused several messages in a row. Check the number and your payment method at Meta, then resume: those people will be tried again.',
};

/** Mounted only while the campaign is being sent. */
function LiveProgress() {
    usePoll(15000, {
        only: ['campaign', 'clicks', 'holding', 'recipients'],
    });

    return null;
}

/** One campaign (PRD 13.7): how far it got, and what each person did. */
export default function CampaignPage({
    account,
    campaign,
    clicks,
    holding,
    view,
    recipients,
}: {
    account: WhatsAppAccount;
    campaign: WhatsAppCampaign;
    clicks: { text: string; count: number }[];
    holding: {
        reason: 'quiet_hours' | 'daily_limit';
        until: string | null;
    } | null;
    view: string;
    recipients: Paginated<WhatsAppCampaignRecipient>;
}) {
    const { t } = useTranslation();
    const started = campaign.started_at !== null;

    return (
        <WhatsAppLayout account={account}>
            <Head title={campaign.name} />
            {campaign.status === 'sending' && <LiveProgress />}

            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex min-w-0 items-start gap-2">
                    <Button
                        asChild
                        variant="ghost"
                        size="icon"
                        aria-label={t('Back to campaigns')}
                    >
                        <Link
                            href={campaignsIndex({
                                query: { account: account.id },
                            })}
                        >
                            <ArrowLeft className="size-4" />
                        </Link>
                    </Button>
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-lg font-semibold break-words">
                                {campaign.name}
                            </h1>
                            <CampaignStatusBadge status={campaign.status} />
                        </div>
                        <p className="text-sm text-muted-foreground">
                            {[
                                campaign.template_name,
                                t(':count recipients', {
                                    count: formatCount(
                                        campaign.recipients_count,
                                    ),
                                }),
                                started
                                    ? t('started :date', {
                                          date: formatDateTime(
                                              campaign.started_at ?? '',
                                          ),
                                      })
                                    : campaign.scheduled_at &&
                                      t('planned for :date', {
                                          date: formatDateTime(
                                              campaign.scheduled_at,
                                          ),
                                      }),
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    </div>
                </div>
                <div className="flex items-center gap-2">
                    {campaign.status === 'scheduled' && (
                        <Button asChild variant="outline">
                            <Link href={editCampaign(campaign.id)}>
                                <Pencil className="size-4" />
                                {t('Edit')}
                            </Link>
                        </Button>
                    )}
                    <CampaignActions campaign={campaign} prominent />
                </div>
            </div>

            {campaign.status === 'paused' && (
                <Alert>
                    <CirclePause />
                    <AlertTitle>{t('Paused')}</AlertTitle>
                    <AlertDescription>
                        {t(pauseReasons[campaign.pause_reason ?? 'user'])}
                    </AlertDescription>
                </Alert>
            )}
            {holding && (
                <Alert>
                    <Clock />
                    <AlertTitle>
                        {holding.reason === 'quiet_hours'
                            ? t('Waiting for the end of quiet hours')
                            : t("Today's Meta limit is reached")}
                    </AlertTitle>
                    <AlertDescription>
                        {holding.reason === 'quiet_hours' && holding.until
                            ? t('It continues on :date.', {
                                  date: formatDateTime(holding.until),
                              })
                            : t(
                                  'The rest goes out by itself as the limit frees up, within 24 hours.',
                              )}
                    </AlertDescription>
                </Alert>
            )}

            {started && <CampaignResults campaign={campaign} clicks={clicks} />}

            {started && (
                <DataTableCard>
                    <DataTableCardToolbar>
                        <ToggleGroup
                            type="single"
                            value={view}
                            onValueChange={(next: string) => {
                                if (next) {
                                    router.get(
                                        showCampaign(campaign.id).url,
                                        next === 'all' ? {} : { view: next },
                                        {
                                            preserveScroll: true,
                                            preserveState: true,
                                            only: ['recipients', 'view'],
                                        },
                                    );
                                }
                            }}
                            className="flex-wrap justify-start"
                            aria-label={t('Show')}
                        >
                            {views.map((item) => (
                                <ToggleGroupItem
                                    key={item.value}
                                    value={item.value}
                                    size="sm"
                                >
                                    {t(item.label)}
                                </ToggleGroupItem>
                            ))}
                        </ToggleGroup>
                    </DataTableCardToolbar>
                    <DataTableCardTable>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Customer')}</TableHead>
                                    <TableHead>{t('Status')}</TableHead>
                                    <TableHead>{t('Their reply')}</TableHead>
                                    <TableHead>{t('Sent')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {recipients.data.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={4}
                                            className="py-10 text-center text-sm text-muted-foreground"
                                        >
                                            {t('Nobody here.')}
                                        </TableCell>
                                    </TableRow>
                                )}
                                {recipients.data.map((recipient) => (
                                    <RecipientRow
                                        key={recipient.id}
                                        recipient={recipient}
                                    />
                                ))}
                            </TableBody>
                        </Table>
                    </DataTableCardTable>
                    <DataTableCardFooter>
                        <DataTablePaginationServer
                            paginated={recipients}
                            noun={{ one: 'recipient', many: 'recipients' }}
                        />
                    </DataTableCardFooter>
                </DataTableCard>
            )}
        </WhatsAppLayout>
    );
}

function RecipientRow({ recipient }: { recipient: WhatsAppCampaignRecipient }) {
    const { t } = useTranslation();
    const status = recipientStatus[recipient.status];

    return (
        <TableRow>
            <TableCell>
                <span className="block font-medium">
                    {recipient.name || t('No name')}
                </span>
                <span className="block text-sm text-muted-foreground tabular-nums">
                    {recipient.phone ?? t('Erased')}
                </span>
            </TableCell>
            <TableCell className="max-w-72 whitespace-normal">
                <span className={cn('text-sm', status.className)}>
                    {t(status.label)}
                </span>
                {recipient.error && (
                    <span className="block text-xs break-words text-muted-foreground">
                        {recipient.error}
                    </span>
                )}
            </TableCell>
            <TableCell className="max-w-80 whitespace-normal">
                <div className="flex flex-wrap items-center gap-2 text-sm">
                    {recipient.clicked_button && (
                        <Badge variant="secondary">
                            {recipient.clicked_button}
                        </Badge>
                    )}
                    {recipient.reply &&
                        recipient.reply !== recipient.clicked_button && (
                            <span className="break-words" dir="auto">
                                {recipient.reply}
                            </span>
                        )}
                    {recipient.opted_out_at && (
                        <span className="text-xs text-muted-foreground">
                            {t('Opted out')}
                        </span>
                    )}
                </div>
            </TableCell>
            <TableCell className="text-sm whitespace-nowrap text-muted-foreground tabular-nums">
                {recipient.sent_at && formatDateTime(recipient.sent_at)}
            </TableCell>
        </TableRow>
    );
}
