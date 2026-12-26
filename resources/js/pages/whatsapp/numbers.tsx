import { Head, Link, router } from '@inertiajs/react';
import { ChevronRight, Phone, Plus, Star } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import { cn } from '@/lib/utils';
import { link as linkNumber } from '@/routes/whatsapp';
import { show as showNumber } from '@/routes/whatsapp/numbers';
import type { WhatsAppAccount, WhatsAppNumberRow } from '@/types';

const qualityTone: Record<string, string> = {
    GREEN: 'bg-emerald-500',
    YELLOW: 'bg-[#EFA22C]',
    RED: 'bg-destructive',
};

/**
 * The linked numbers (UC-W1), one row each: who it is, how healthy,
 * which stores use it and how much is set up on it. Everything else is
 * on the number's own page.
 */
export default function WhatsAppNumbers({
    account,
    accounts,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppNumberRow[];
}) {
    const { t } = useTranslation();

    return (
        <WhatsAppLayout
            account={account}
            accounts={accounts}
            actions={
                accounts.length > 0 && (
                    <Button asChild>
                        <Link href={linkNumber()}>
                            <Plus className="size-4" />
                            {t('Link a number')}
                        </Link>
                    </Button>
                )
            }
        >
            <Head title={t('WhatsApp numbers')} />
            <h1 className="sr-only">{t('WhatsApp numbers')}</h1>

            {accounts.length === 0 ? (
                <Empty className="border py-16">
                    <EmptyHeader>
                        <EmptyMedia variant="icon">
                            <Phone />
                        </EmptyMedia>
                        <EmptyTitle>{t('No number linked yet')}</EmptyTitle>
                        <EmptyDescription>
                            {t(
                                'Link the WhatsApp Business number your customers know. Meta bills you directly for conversations; EasyFlow adds nothing.',
                            )}
                        </EmptyDescription>
                    </EmptyHeader>
                    <EmptyContent>
                        <Button asChild>
                            <Link href={linkNumber()}>
                                <Plus className="size-4" />
                                {t('Link a number')}
                            </Link>
                        </Button>
                    </EmptyContent>
                </Empty>
            ) : (
                <div className="overflow-hidden rounded-xl border">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Number')}</TableHead>
                                <TableHead>{t('Status')}</TableHead>
                                <TableHead>{t('Quality')}</TableHead>
                                <TableHead>{t('Stores')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Templates')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('Automations')}
                                </TableHead>
                                <TableHead className="w-0" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {accounts.map((row) => {
                                const href = showNumber(row.id);
                                const tokenInvalid =
                                    row.status === 'token_invalid';

                                return (
                                    <TableRow
                                        key={row.id}
                                        className="cursor-pointer"
                                        onClick={() => router.visit(href)}
                                    >
                                        <TableCell>
                                            <div className="flex items-center gap-2">
                                                <div>
                                                    <Link
                                                        href={href}
                                                        className="font-medium tabular-nums hover:underline"
                                                        onClick={(e) =>
                                                            e.stopPropagation()
                                                        }
                                                    >
                                                        {
                                                            row.display_phone_number
                                                        }
                                                    </Link>
                                                    <p className="text-xs text-muted-foreground">
                                                        {row.verified_name}
                                                    </p>
                                                </div>
                                                {row.is_default && (
                                                    <Badge
                                                        variant="secondary"
                                                        className="font-medium"
                                                    >
                                                        <Star className="size-3" />
                                                        {t('Default')}
                                                    </Badge>
                                                )}
                                            </div>
                                        </TableCell>
                                        <TableCell>
                                            {tokenInvalid ? (
                                                <Badge variant="destructive">
                                                    {t('Token expired')}
                                                </Badge>
                                            ) : (
                                                <Badge
                                                    variant="outline"
                                                    className="border-transparent bg-emerald-500/12 font-semibold text-emerald-700 dark:text-emerald-400"
                                                >
                                                    {t('Active')}
                                                </Badge>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <span className="flex items-center gap-2">
                                                <span
                                                    className={cn(
                                                        'size-2 rounded-full',
                                                        qualityTone[
                                                            row.quality_rating ??
                                                                ''
                                                        ] ??
                                                            'bg-muted-foreground/40',
                                                    )}
                                                    aria-hidden
                                                />
                                                {row.quality_rating
                                                    ? t(
                                                          row.quality_rating.charAt(
                                                              0,
                                                          ) +
                                                              row.quality_rating
                                                                  .slice(1)
                                                                  .toLowerCase(),
                                                      )
                                                    : t('Not rated yet')}
                                            </span>
                                        </TableCell>
                                        <TableCell className="max-w-56 truncate">
                                            {row.stores.length > 0 ? (
                                                <span className="text-sm">
                                                    {row.stores
                                                        .map((s) => s.name)
                                                        .join(', ')}
                                                </span>
                                            ) : (
                                                <span className="text-sm text-muted-foreground">
                                                    {row.is_default
                                                        ? t('All other stores')
                                                        : t('No store yet')}
                                                </span>
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            <span className="font-medium">
                                                {row.templates_approved}
                                            </span>
                                            <span className="text-muted-foreground">
                                                {' '}
                                                / {row.templates_total}
                                            </span>
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {row.automations_active}
                                        </TableCell>
                                        <TableCell
                                            onClick={(e) => e.stopPropagation()}
                                        >
                                            <div className="flex items-center justify-end gap-1">
                                                <Button
                                                    asChild
                                                    variant="outline"
                                                    size="sm"
                                                >
                                                    <Link href={href}>
                                                        {t('Manage')}
                                                        <ChevronRight className="size-4" />
                                                    </Link>
                                                </Button>
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                </div>
            )}
        </WhatsAppLayout>
    );
}
