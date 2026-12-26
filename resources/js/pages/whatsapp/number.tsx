import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, FileText, Workflow } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { AutoConfirmationCard } from '@/components/whatsapp/auto-confirmation-card';
import { NumberCard } from '@/components/whatsapp/number-card';
import { TemplateStatusBadge } from '@/components/whatsapp/template-status-badge';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import { index as numbersIndex } from '@/routes/whatsapp';
import { index as automationsIndex } from '@/routes/whatsapp/automations';
import { index as templatesIndex } from '@/routes/whatsapp/templates';
import type {
    WhatsAppAccount,
    WhatsAppAccountSummary,
    WhatsAppAutomation,
    WhatsAppTemplate,
} from '@/types';

/**
 * One number's page: health and controls, which stores use it, its
 * auto-confirmation, and a glance at what it sends with links into the
 * full Templates and Automations tabs scoped to it.
 */
export default function WhatsAppNumber({
    account,
    accounts,
    storeIds,
    stores,
    templates,
    automations,
    signup,
}: {
    account: WhatsAppAccount;
    accounts: WhatsAppAccountSummary[];
    storeIds: number[];
    stores: { id: number; name: string }[];
    templates: WhatsAppTemplate[];
    automations: WhatsAppAutomation[];
    signup: {
        app_id: string | null;
        config_id: string | null;
        api_version: string | null;
        webhook_url: string;
    };
}) {
    const { t } = useTranslation();
    const scoped = { query: { account: account.id } };

    return (
        <WhatsAppLayout
            account={account}
            accounts={accounts}
            actions={
                <Button asChild variant="ghost">
                    <Link href={numbersIndex()}>
                        <ArrowLeft className="size-4" />
                        {t('All numbers')}
                    </Link>
                </Button>
            }
        >
            <Head
                title={account.display_phone_number ?? t('WhatsApp number')}
            />
            <h1 className="sr-only">
                {t('WhatsApp number :number', {
                    number: account.display_phone_number ?? '',
                })}
            </h1>

            <NumberCard
                key={`number-${account.id}`}
                account={account}
                automations={automations}
                signup={signup}
                stores={stores}
                storeIds={storeIds}
            />

            <AutoConfirmationCard
                key={`confirmation-${account.id}`}
                account={account}
                templates={templates}
            />

            <div className="grid gap-6 lg:grid-cols-2">
                <Card>
                    <CardHeader>
                        <div className="flex items-start justify-between gap-3">
                            <div className="space-y-1.5">
                                <CardTitle className="flex items-center gap-2">
                                    <FileText className="size-5 text-muted-foreground" />
                                    {t('Templates')}
                                </CardTitle>
                                <CardDescription>
                                    {t(':approved of :total approved by Meta', {
                                        approved: templates.filter(
                                            (tpl) => tpl.status === 'approved',
                                        ).length,
                                        total: templates.length,
                                    })}
                                </CardDescription>
                            </div>
                            <Button asChild variant="outline" size="sm">
                                <Link href={templatesIndex(scoped)}>
                                    {t('Manage')}
                                </Link>
                            </Button>
                        </div>
                    </CardHeader>
                    <CardContent className="p-0">
                        {templates.length === 0 ? (
                            <p className="px-4 pb-4 text-sm text-muted-foreground">
                                {t('No template yet')}
                            </p>
                        ) : (
                            <ul className="divide-y">
                                {templates.slice(0, 6).map((tpl) => (
                                    <li
                                        key={tpl.id}
                                        className="flex items-center justify-between gap-3 px-4 py-2.5 text-sm"
                                    >
                                        <span className="truncate">
                                            {tpl.name}{' '}
                                            <span className="text-xs text-muted-foreground uppercase">
                                                {tpl.language}
                                            </span>
                                        </span>
                                        <TemplateStatusBadge
                                            status={tpl.status}
                                        />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <div className="flex items-start justify-between gap-3">
                            <div className="space-y-1.5">
                                <CardTitle className="flex items-center gap-2">
                                    <Workflow className="size-5 text-muted-foreground" />
                                    {t('Automations')}
                                </CardTitle>
                                <CardDescription>
                                    {t(':active active', {
                                        active: automations.filter(
                                            (a) => a.is_active,
                                        ).length,
                                    })}
                                </CardDescription>
                            </div>
                            <Button asChild variant="outline" size="sm">
                                <Link href={automationsIndex(scoped)}>
                                    {t('Manage')}
                                </Link>
                            </Button>
                        </div>
                    </CardHeader>
                    <CardContent className="p-0">
                        {automations.length === 0 ? (
                            <p className="px-4 pb-4 text-sm text-muted-foreground">
                                {t('No automation yet')}
                            </p>
                        ) : (
                            <ul className="divide-y">
                                {automations.slice(0, 6).map((a) => (
                                    <li
                                        key={a.id}
                                        className="flex items-center justify-between gap-3 px-4 py-2.5 text-sm"
                                    >
                                        <span className="truncate">
                                            {a.name}
                                        </span>
                                        <span className="shrink-0 text-xs text-muted-foreground tabular-nums">
                                            {a.is_active
                                                ? t(':count sent', {
                                                      count: a.sent_count,
                                                  })
                                                : t('Off')}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            </div>
        </WhatsAppLayout>
    );
}
