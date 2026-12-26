import { router } from '@inertiajs/react';
import { MoreHorizontal, Plus, Workflow } from 'lucide-react';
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
import { useTranslation } from '@/hooks/use-translation';
import {
    destroy as destroyAutomation,
    toggle as toggleAutomation,
} from '@/routes/whatsapp/automations';
import type {
    WhatsAppAutomation,
    WhatsAppAutomationTrigger,
    WhatsAppTemplate,
} from '@/types';

/**
 * Automations (UC-W4, Phase 1): each flow reads as a sentence with its
 * sent count and an on/off switch, as the PRD asks.
 */
export function AutomationsCard({
    automations,
    templates,
    stores,
    triggers,
    accountId,
}: {
    automations: WhatsAppAutomation[];
    templates: WhatsAppTemplate[];
    stores: { id: number; name: string }[];
    triggers: { value: WhatsAppAutomationTrigger; label: string }[];
    /** The number new automations are created on. */
    accountId: number;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState<WhatsAppAutomation | null>(null);

    const edit = (automation: WhatsAppAutomation | null) => {
        setEditing(automation);
        setOpen(true);
    };

    const sentence = (a: WhatsAppAutomation) => {
        const trigger =
            triggers.find((tr) => tr.value === a.trigger)?.label ?? a.trigger;
        const template = templates.find((tpl) => tpl.id === a.template_id);
        const storeNames = (a.store_ids ?? [])
            .map((id) => stores.find((s) => s.id === id)?.name)
            .filter(Boolean);

        return {
            when: t(trigger),
            where:
                storeNames.length > 0 ? storeNames.join(', ') : t('all stores'),
            send: template?.name ?? t('a deleted template'),
            broken: !template || template.status !== 'approved',
        };
    };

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
                    <Button type="button" size="sm" onClick={() => edit(null)}>
                        <Plus className="size-4" />
                        {t('New automation')}
                    </Button>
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
                            const s = sentence(automation);

                            return (
                                <li
                                    key={automation.id}
                                    className="flex items-center gap-4 px-6 py-4"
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
                                        <button
                                            type="button"
                                            className="block truncate text-left text-sm font-semibold hover:underline"
                                            onClick={() => edit(automation)}
                                        >
                                            {automation.name}
                                        </button>
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'When :when, for :where, send :send',
                                                {
                                                    when: s.when.toLowerCase(),
                                                    where: s.where,
                                                    send: s.send,
                                                },
                                            )}
                                            {s.broken &&
                                                automation.is_active && (
                                                    <span className="text-destructive">
                                                        {' · '}
                                                        {t(
                                                            'template not approved, nothing is sent',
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
                                            <DropdownMenuItem
                                                onSelect={() =>
                                                    edit(automation)
                                                }
                                            >
                                                {t('Edit')}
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
                open={open}
                onOpenChange={setOpen}
                automation={editing}
                templates={templates}
                stores={stores}
                triggers={triggers}
                accountId={accountId}
            />
        </Card>
    );
}
