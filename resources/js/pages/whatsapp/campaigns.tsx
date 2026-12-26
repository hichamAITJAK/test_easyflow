import { Head, Link, router, usePoll } from '@inertiajs/react';
import { FileText, Megaphone, Plus } from 'lucide-react';
import {
    DataTableCard,
    DataTableCardFooter,
    DataTableCardTable,
} from '@/components/data-table/data-table-card';
import { DataTablePaginationServer } from '@/components/data-table/data-table-pagination-server';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { Progress } from '@/components/ui/progress';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { CampaignActions } from '@/components/whatsapp/campaign/campaign-actions';
import { CampaignStatusBadge } from '@/components/whatsapp/campaign/campaign-status-badge';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import { formatDateTime } from '@/lib/format';
import { campaignProgress, formatCount } from '@/lib/whatsapp-campaign';
import {
    create as createCampaign,
    edit as editCampaign,
    show as showCampaign,
} from '@/routes/whatsapp/campaigns';
import { index as templatesIndex } from '@/routes/whatsapp/templates';
import type {
    Paginated,
    WhatsAppAccount,
    WhatsAppAccountSummary,
    WhatsAppCampaign,
} from '@/types';

/** Mounted only while something is being sent. */
function LiveProgress() {
    usePoll(15000, { only: ['campaigns'] });

    return null;
}

/** Every campaign of a number (PRD 13.7), newest first. */
export default function WhatsAppCampaigns({
    account,
    accounts,
    campaigns,
    hasTemplate,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppAccountSummary[];
    campaigns: Paginated<WhatsAppCampaign>;
    /** Whether an approved Marketing template exists to send. */
    hasTemplate: boolean;
}) {
    const { t } = useTranslation();
    const query = account ? { query: { account: account.id } } : undefined;
    const isEmpty = campaigns.total === 0;

    const newCampaign = (
        <Button asChild>
            <Link href={createCampaign(query)}>
                <Plus className="size-4" />
                {t('New campaign')}
            </Link>
        </Button>
    );

    return (
        <WhatsAppLayout
            account={account}
            accounts={accounts}
            actions={account && hasTemplate && !isEmpty && newCampaign}
        >
            <Head title={t('WhatsApp campaigns')} />
            <h1 className="sr-only">{t('WhatsApp campaigns')}</h1>
            {campaigns.data.some((c) => c.status === 'sending') && (
                <LiveProgress />
            )}

            {isEmpty ? (
                <Empty className="border py-16">
                    <EmptyHeader>
                        <EmptyMedia variant="icon">
                            {hasTemplate ? <Megaphone /> : <FileText />}
                        </EmptyMedia>
                        <EmptyTitle>
                            {hasTemplate
                                ? t('No campaign yet')
                                : t('First, a Marketing template')}
                        </EmptyTitle>
                        <EmptyDescription>
                            {hasTemplate
                                ? t(
                                      'Write to your customers all at once: a sale, a new product, or a word to those who have not ordered in a while.',
                                  )
                                : t(
                                      'Campaigns send a template Meta has approved in the Marketing category. Create one, submit it, and come back once it is approved.',
                                  )}
                        </EmptyDescription>
                    </EmptyHeader>
                    <EmptyContent>
                        {hasTemplate ? (
                            newCampaign
                        ) : (
                            <Button asChild>
                                <Link href={templatesIndex(query)}>
                                    {t('Go to templates')}
                                </Link>
                            </Button>
                        )}
                    </EmptyContent>
                </Empty>
            ) : (
                <DataTableCard>
                    <DataTableCardTable>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Campaign')}</TableHead>
                                    <TableHead>{t('Status')}</TableHead>
                                    <TableHead className="text-right">
                                        {t('Audience')}
                                    </TableHead>
                                    <TableHead>{t('Progress')}</TableHead>
                                    <TableHead>{t('Date')}</TableHead>
                                    <TableHead className="w-0" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {campaigns.data.map((campaign) => (
                                    <CampaignRow
                                        key={campaign.id}
                                        campaign={campaign}
                                    />
                                ))}
                            </TableBody>
                        </Table>
                    </DataTableCardTable>
                    <DataTableCardFooter>
                        <DataTablePaginationServer
                            paginated={campaigns}
                            noun={{ one: 'campaign', many: 'campaigns' }}
                        />
                    </DataTableCardFooter>
                </DataTableCard>
            )}
        </WhatsAppLayout>
    );
}

function CampaignRow({ campaign }: { campaign: WhatsAppCampaign }) {
    const { t } = useTranslation();
    const href =
        campaign.status === 'draft'
            ? editCampaign(campaign.id)
            : showCampaign(campaign.id);
    const started = campaign.started_at !== null;
    const progress = campaignProgress(campaign);
    const date =
        campaign.finished_at ??
        campaign.started_at ??
        campaign.scheduled_at ??
        campaign.created_at;

    return (
        <TableRow className="cursor-pointer" onClick={() => router.visit(href)}>
            <TableCell className="max-w-72">
                <Link
                    href={href}
                    className="block truncate font-medium hover:underline"
                    onClick={(e) => e.stopPropagation()}
                >
                    {campaign.name}
                </Link>
                <span className="block truncate text-sm text-muted-foreground">
                    {campaign.template_name ?? t('No template')}
                </span>
            </TableCell>
            <TableCell>
                <CampaignStatusBadge status={campaign.status} />
            </TableCell>
            <TableCell className="text-right tabular-nums">
                {formatCount(campaign.recipients_count)}
            </TableCell>
            <TableCell>
                {started ? (
                    <div className="flex items-center gap-2">
                        <Progress
                            value={progress}
                            className="h-1.5 w-24"
                            aria-label={t('Progress')}
                        />
                        <span className="text-sm text-muted-foreground tabular-nums">
                            {progress}%
                        </span>
                    </div>
                ) : (
                    <span className="text-sm text-muted-foreground">
                        {t('Not started')}
                    </span>
                )}
            </TableCell>
            <TableCell className="text-sm whitespace-nowrap text-muted-foreground tabular-nums">
                {date && formatDateTime(date)}
            </TableCell>
            <TableCell onClick={(e) => e.stopPropagation()}>
                <CampaignActions campaign={campaign} />
            </TableCell>
        </TableRow>
    );
}
