import { Link } from '@inertiajs/react';
import { ArrowRight, Pencil, Send } from 'lucide-react';
import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardAction,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    CHAT_BACKGROUND,
    MessageBubble,
} from '@/components/whatsapp/template-preview';
import { TemplateStatusBadge } from '@/components/whatsapp/template-status-badge';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { isRtl, templateCategories } from '@/lib/whatsapp-template';
import { index as templatesIndex } from '@/routes/whatsapp/templates';
import type { WhatsAppAccount, WhatsAppTemplate } from '@/types';

/** The number's templates: one shown as the customer sees it. */
export function NumberTemplatesCard({
    account,
    templates,
    usedBy,
    sample,
    onTest,
    onEdit,
}: {
    account: WhatsAppAccount;
    templates: WhatsAppTemplate[];
    /** Automation names by template id. */
    usedBy: Record<string, string[]>;
    sample: Record<string, string>;
    onTest: (template: WhatsAppTemplate) => void;
    onEdit: (template: WhatsAppTemplate) => void;
}) {
    const { t } = useTranslation();
    const [chosen, setChosen] = useState<number | null>(null);
    // The ones that can be sent come first.
    const listed = [...templates].sort(
        (a, b) =>
            Number(b.status === 'approved') - Number(a.status === 'approved'),
    );
    const shown = listed.find((tpl) => tpl.id === chosen) ?? listed[0];
    const uses = shown ? (usedBy[shown.id] ?? []) : [];

    return (
        <Card className="gap-0 pb-0">
            <CardHeader className="pb-4">
                <CardTitle>{t('Templates')}</CardTitle>
                <CardDescription>
                    {t(':approved of :total approved by Meta', {
                        approved: templates.filter(
                            (tpl) => tpl.status === 'approved',
                        ).length,
                        total: templates.length,
                    })}
                </CardDescription>
                <CardAction>
                    <Button asChild variant="ghost" size="sm">
                        <Link
                            href={templatesIndex({
                                query: { account: account.id },
                            })}
                        >
                            {t('View all')}
                            <ArrowRight />
                        </Link>
                    </Button>
                </CardAction>
            </CardHeader>
            {shown ? (
                <CardContent className="flex min-h-0 flex-1 flex-col px-0">
                    <div
                        className={cn(
                            'flex h-60 shrink-0 justify-center overflow-hidden px-4 pt-4',
                            CHAT_BACKGROUND,
                        )}
                        role="group"
                        aria-label={t('Message preview')}
                    >
                        <div className="h-fit w-full max-w-72">
                            <MessageBubble
                                headerText={shown.header_text}
                                body={shown.body}
                                footer={shown.footer}
                                buttons={shown.buttons}
                                values={sample}
                                rtl={isRtl(shown.language)}
                            />
                        </div>
                    </div>
                    <div className="space-y-3 border-y px-4 py-3">
                        <div className="flex flex-wrap items-center gap-2">
                            <h3 className="min-w-0 truncate font-semibold">
                                {shown.name}
                            </h3>
                            <TemplateStatusBadge status={shown.status} />
                            <Badge variant="outline">
                                {t(templateCategories[shown.category])}
                            </Badge>
                        </div>
                        <p className="line-clamp-2 text-xs text-muted-foreground">
                            {uses.length > 0
                                ? t('Used by :names', {
                                      names: uses.join(', '),
                                  })
                                : t('Not used by an automation')}
                        </p>
                        <div className="flex gap-2">
                            {shown.status === 'approved' &&
                                account.status === 'active' && (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        onClick={() => onTest(shown)}
                                    >
                                        <Send />
                                        {t('Send a test')}
                                    </Button>
                                )}
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => onEdit(shown)}
                            >
                                <Pencil />
                                {t('Edit')}
                            </Button>
                        </div>
                    </div>
                    <ul className="max-h-56 divide-y overflow-y-auto">
                        {listed.map((tpl) => (
                            <li key={tpl.id}>
                                <button
                                    type="button"
                                    aria-pressed={tpl === shown}
                                    onClick={() => setChosen(tpl.id)}
                                    className="flex w-full items-center justify-between gap-3 px-4 py-2.5 text-left outline-none hover:bg-muted/60 focus-visible:bg-muted aria-pressed:bg-muted"
                                >
                                    <span className="min-w-0 truncate">
                                        {tpl.name}{' '}
                                        <span className="text-xs text-muted-foreground uppercase">
                                            {tpl.language}
                                        </span>
                                    </span>
                                    <TemplateStatusBadge status={tpl.status} />
                                </button>
                            </li>
                        ))}
                    </ul>
                </CardContent>
            ) : (
                <CardContent className="pb-4 text-muted-foreground">
                    {t('No template yet')}
                </CardContent>
            )}
        </Card>
    );
}
