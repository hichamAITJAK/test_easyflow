import { Link, router } from '@inertiajs/react';
import { MoreHorizontal, Workflow } from 'lucide-react';
import { useState } from 'react';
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
import { Switch } from '@/components/ui/switch';
import { AutomationSheet } from '@/components/whatsapp/automation-sheet';
import { NewAutomationDialog } from '@/components/whatsapp/flow/new-automation-dialog';
import { useTranslation } from '@/hooks/use-translation';
import { flowSentence, unapprovedTemplate } from '@/lib/whatsapp-flow';
import type { FlowContext } from '@/lib/whatsapp-flow';
import {
    destroy as destroyAutomation,
    edit as editAutomation,
    toggle as toggleAutomation,
} from '@/routes/whatsapp/automations';
import type {
    WhatsAppAutomation,
    WhatsAppTemplate,
    WhatsAppTriggerOption,
} from '@/types';

/**
 * Automations (UC-W4): each flow reads as a sentence with its
 * sent count and an on/off switch, as the PRD asks.
 */
export function AutomationsCard({
    automations,
    templates,
    stores,
    agents,
    sources,
    triggers,
    accountId,
}: {
    automations: WhatsAppAutomation[];
    templates: WhatsAppTemplate[];
    stores: { id: number; name: string }[];
    agents: { id: number; name: string }[];
    sources: { value: string; label: string }[];
    triggers: WhatsAppTriggerOption[];
    /** The number new automations are created on. */
    accountId: number;
}) {
    const { t } = useTranslation();
    const [quickForm, setQuickForm] = useState(false);
    const ctx: FlowContext = { triggers, templates, stores, agents, sources };

    return (
        <Card>
            <CardHeader>
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="space-y-1.5">
                        <CardTitle className="flex items-center gap-2">
                            <Workflow className="size-5 text-muted-foreground" />
                            {t('Automations')}
                        </CardTitle>
                        <CardDescription>
                            {t(
                                'Keep customers posted without an agent: out for delivery, delivered, and more.',
                            )}
                        </CardDescription>
                    </div>
                    <NewAutomationDialog
                        accountId={accountId}
                        onQuickForm={() => setQuickForm(true)}
                    />
                </div>
            </CardHeader>
            <CardContent className="p-0">
                {automations.length === 0 ? (
                    <Empty className="border-0 py-10">
                        <EmptyHeader>
                            <EmptyMedia variant="icon">
                                <Workflow />
                            </EmptyMedia>
                            <EmptyTitle>{t('No automation yet')}</EmptyTitle>
                            <EmptyDescription>
                                {t(
                                    'Start with "Out for delivery → delivery reminder": fewer missed deliveries, no extra calls.',
                                )}
                            </EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                ) : (
                    <ul className="divide-y">
                        {automations.map((automation) => {
                            const broken = automation.flow.nodes.some((node) =>
                                unapprovedTemplate(node, templates),
                            );

                            return (
                                <li
                                    key={automation.id}
                                    className="flex items-center gap-4 px-4 py-4"
                                >
                                    <Switch
                                        checked={automation.is_active}
                                        onCheckedChange={(checked: boolean) =>
                                            router.post(
                                                toggleAutomation(automation.id)
                                                    .url,
                                                { is_active: checked },
                                                { preserveScroll: true },
                                            )
                                        }
                                        aria-label={t('Enable :name', {
                                            name: automation.name,
                                        })}
                                    />
                                    <div className="min-w-0 flex-1">
                                        <Link
                                            href={editAutomation(automation.id)}
                                            className="block truncate text-sm font-semibold hover:underline"
                                        >
                                            {automation.name}
                                        </Link>
                                        <p className="text-sm text-muted-foreground">
                                            {flowSentence(
                                                automation.flow,
                                                ctx,
                                                t,
                                            )}
                                            {broken && automation.is_active && (
                                                <span className="text-destructive">
                                                    {' · '}
                                                    {t(
                                                        'a template is not approved, it is not sent',
                                                    )}
                                                </span>
                                            )}
                                        </p>
                                    </div>
                                    <span className="shrink-0 text-sm text-muted-foreground tabular-nums">
                                        {t(':count sent', {
                                            count: automation.sent_count,
                                        })}
                                    </span>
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
                                            <DropdownMenuItem asChild>
                                                <Link
                                                    href={editAutomation(
                                                        automation.id,
                                                    )}
                                                >
                                                    {t('Edit')}
                                                </Link>
                                            </DropdownMenuItem>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem
                                                variant="destructive"
                                                onSelect={() =>
                                                    router.delete(
                                                        destroyAutomation(
                                                            automation.id,
                                                        ).url,
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                {t('Delete')}
                                            </DropdownMenuItem>
                                        </DropdownMenuContent>
                                    </DropdownMenu>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </CardContent>

            <AutomationSheet
                open={quickForm}
                onOpenChange={setQuickForm}
                templates={templates}
                stores={stores}
                // Words and a reply need the canvas.
                triggers={triggers.filter((tr) => tr.category !== 'message')}
                accountId={accountId}
            />
        </Card>
    );
}
