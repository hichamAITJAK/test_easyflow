import { Link } from '@inertiajs/react';
import { ArrowDown, ArrowUp } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTranslation } from '@/hooks/use-translation';
import { formatCount } from '@/lib/whatsapp-campaign';
import {
    categoryColor,
    formatPercent,
    formatUsd,
    priceCategories,
    share,
} from '@/lib/whatsapp-usage';
import { show as showNumber } from '@/routes/whatsapp/numbers';
import type {
    WhatsAppPriceCategory,
    WhatsAppUsage,
    WhatsAppUsageTemplate,
} from '@/types';

const num = 'text-right tabular-nums';

function TableCard({
    title,
    description,
    children,
}: {
    title: string;
    description: string;
    children: ReactNode;
}) {
    return (
        <Card className="gap-0 pb-0">
            <CardHeader className="border-b">
                <CardTitle>{title}</CardTitle>
                <CardDescription>{description}</CardDescription>
            </CardHeader>
            <CardContent className="px-0 [&_td:first-child]:pl-4 [&_td:last-child]:pr-4 [&_th:first-child]:pl-4 [&_th:last-child]:pr-4">
                {children}
            </CardContent>
        </Card>
    );
}

function CategoryDot({ category }: { category: WhatsAppPriceCategory }) {
    return (
        <span
            aria-hidden
            className="mr-2 inline-block size-2.5 rounded-xs"
            style={{ background: categoryColor(category) }}
        />
    );
}

function EmptyRow({ columns }: { columns: number }) {
    const { t } = useTranslation();

    return (
        <TableRow>
            <TableCell
                colSpan={columns}
                className="py-8 text-center text-muted-foreground"
            >
                {t('Nothing sent in this period')}
            </TableCell>
        </TableRow>
    );
}

/** What Meta bills, category by category. */
export function CategoriesTable({ usage }: { usage: WhatsAppUsage }) {
    const { t } = useTranslation();
    const { totals } = usage;

    return (
        <TableCard
            title={t('By category')}
            description={t('Meta charges each delivered message by category')}
        >
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('Category')}</TableHead>
                        <TableHead className={num}>{t('Sent')}</TableHead>
                        <TableHead className={num}>{t('Free')}</TableHead>
                        <TableHead className={num}>{t('Billed')}</TableHead>
                        <TableHead className={num}>{t('Price')}</TableHead>
                        <TableHead className={num}>{t('Cost')}</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {usage.categories.map((row) => (
                        <TableRow key={row.category}>
                            <TableCell>
                                <CategoryDot category={row.category} />
                                {t(priceCategories[row.category].label)}
                            </TableCell>
                            <TableCell className={num}>
                                {formatCount(row.sent)}
                            </TableCell>
                            <TableCell className={num}>
                                {formatCount(row.free)}
                            </TableCell>
                            <TableCell className={num}>
                                {formatCount(row.paid)}
                            </TableCell>
                            <TableCell className={num}>
                                {formatUsd(row.rate)}
                            </TableCell>
                            <TableCell className={`${num} font-medium`}>
                                {formatUsd(row.cost)}
                            </TableCell>
                        </TableRow>
                    ))}
                    {usage.categories.length === 0 && <EmptyRow columns={6} />}
                </TableBody>
                {usage.categories.length > 0 && (
                    <TableFooter>
                        <TableRow>
                            <TableCell>{t('Total')}</TableCell>
                            <TableCell className={num}>
                                {formatCount(totals.sent)}
                            </TableCell>
                            <TableCell className={num}>
                                {formatCount(totals.free)}
                            </TableCell>
                            <TableCell className={num}>
                                {formatCount(totals.paid)}
                            </TableCell>
                            <TableCell />
                            <TableCell className={num}>
                                {formatUsd(totals.cost)}
                            </TableCell>
                        </TableRow>
                    </TableFooter>
                )}
            </Table>
        </TableCard>
    );
}

type SortKey =
    'name' | 'sent' | 'delivered' | 'read' | 'replied' | 'confirmed' | 'cost';

/** Which messages work, and which only cost. */
export function TemplatesTable({
    templates,
    phones,
}: {
    templates: WhatsAppUsageTemplate[];
    /** By number id. */
    phones: Record<number, string | null>;
}) {
    const { t } = useTranslation();
    const [sort, setSort] = useState<{ key: SortKey; down: boolean }>({
        key: 'sent',
        down: true,
    });
    const rows = [...templates].sort((a, b) => {
        const order =
            sort.key === 'name'
                ? a.name.localeCompare(b.name)
                : a[sort.key] - b[sort.key];

        return sort.down ? -order : order;
    });

    const head = (key: SortKey, label: string) => {
        const on = sort.key === key;
        const Arrow = sort.down ? ArrowDown : ArrowUp;

        return (
            <TableHead
                className={key === 'name' ? undefined : 'text-right'}
                aria-sort={
                    on ? (sort.down ? 'descending' : 'ascending') : undefined
                }
            >
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    className={key === 'name' ? '-ml-2.5' : '-mr-2.5'}
                    onClick={() =>
                        setSort({ key, down: on ? !sort.down : key !== 'name' })
                    }
                >
                    {label}
                    {on && <Arrow />}
                </Button>
            </TableHead>
        );
    };

    const rate = (value: number, of: number) => (
        <TableCell className={num}>
            {formatCount(value)}
            <span className="ml-1.5 inline-block w-9 text-xs text-muted-foreground">
                {of > 0 ? formatPercent(share(value, of)) : '–'}
            </span>
        </TableCell>
    );

    return (
        <TableCard
            title={t('By template')}
            description={t('Click a column to sort')}
        >
            <Table>
                <TableHeader>
                    <TableRow>
                        {head('name', t('Template'))}
                        <TableHead>{t('Number')}</TableHead>
                        {head('sent', t('Sent'))}
                        {head('delivered', t('Arrived'))}
                        {head('read', t('Read'))}
                        {head('replied', t('Replied'))}
                        {head('confirmed', t('Orders confirmed'))}
                        {head('cost', t('Cost'))}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {rows.map((row) => (
                        <TableRow key={row.id}>
                            <TableCell className="font-medium">
                                <CategoryDot category={row.category} />
                                {row.name}{' '}
                                <span className="text-xs font-normal text-muted-foreground uppercase">
                                    {row.language}
                                </span>
                            </TableCell>
                            <TableCell className="text-muted-foreground tabular-nums">
                                {phones[row.account_id]}
                            </TableCell>
                            <TableCell className={num}>
                                {formatCount(row.sent)}
                            </TableCell>
                            {rate(row.delivered, row.sent)}
                            {rate(row.read, row.delivered)}
                            {rate(row.replied, row.delivered)}
                            {rate(row.confirmed, row.delivered)}
                            <TableCell className={`${num} font-medium`}>
                                {formatUsd(row.cost)}
                            </TableCell>
                        </TableRow>
                    ))}
                    {rows.length === 0 && <EmptyRow columns={8} />}
                </TableBody>
            </Table>
        </TableCard>
    );
}

/** How the bill splits between numbers. */
export function NumbersTable({ usage }: { usage: WhatsAppUsage }) {
    const { t } = useTranslation();

    return (
        <TableCard
            title={t('By number')}
            description={t('How the cost splits between your numbers')}
        >
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('Number')}</TableHead>
                        <TableHead>{t('Stores')}</TableHead>
                        <TableHead className={num}>{t('Sent')}</TableHead>
                        <TableHead className={num}>{t('Arrived')}</TableHead>
                        <TableHead className={num}>{t('Cost')}</TableHead>
                        <TableHead className={num}>{t('Share')}</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {usage.numbers.map((row) => (
                        <TableRow key={row.id}>
                            <TableCell>
                                <Link
                                    href={showNumber(row.id)}
                                    className="font-medium tabular-nums hover:underline"
                                >
                                    {row.phone}
                                </Link>
                                <p className="text-xs text-muted-foreground">
                                    {row.name}
                                </p>
                            </TableCell>
                            <TableCell className="min-w-40 whitespace-normal text-muted-foreground">
                                {[
                                    ...row.stores,
                                    ...(row.is_default
                                        ? [t('stores without a number')]
                                        : []),
                                ].join(', ') || '–'}
                            </TableCell>
                            <TableCell className={num}>
                                {formatCount(row.sent)}
                            </TableCell>
                            <TableCell className={num}>
                                {row.sent > 0
                                    ? formatPercent(
                                          share(row.delivered, row.sent),
                                      )
                                    : '–'}
                            </TableCell>
                            <TableCell className={`${num} font-medium`}>
                                {formatUsd(row.cost)}
                            </TableCell>
                            <TableCell className={num}>
                                {usage.totals.cost > 0
                                    ? formatPercent(
                                          share(row.cost, usage.totals.cost),
                                      )
                                    : '–'}
                            </TableCell>
                        </TableRow>
                    ))}
                    {usage.numbers.length === 0 && <EmptyRow columns={6} />}
                </TableBody>
            </Table>
        </TableCard>
    );
}
