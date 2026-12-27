import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useTranslation } from '@/hooks/use-translation';

export type UsageMetric = 'messages' | 'cost';

/** What the bars count. One axis at a time, never both. */
export function MetricToggle({
    value,
    onChange,
}: {
    value: UsageMetric;
    onChange: (value: UsageMetric) => void;
}) {
    const { t } = useTranslation();

    return (
        <ToggleGroup
            type="single"
            variant="outline"
            spacing={0}
            value={value}
            onValueChange={(next) => next && onChange(next as UsageMetric)}
            aria-label={t('What the chart shows')}
        >
            <ToggleGroupItem value="messages" className="px-3!">
                {t('Messages')}
            </ToggleGroupItem>
            <ToggleGroupItem value="cost" className="px-3!">
                {t('Cost')}
            </ToggleGroupItem>
        </ToggleGroup>
    );
}

export type ChartKeyItem = {
    key: string;
    label: string;
    /** A CSS colour. */
    color: string;
};

export function ChartKey({ items }: { items: ChartKeyItem[] }) {
    return (
        <ul className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
            {items.map(({ key, label, color }) => (
                <li key={key} className="flex items-center gap-1.5">
                    <span
                        aria-hidden
                        className="size-2.5 rounded-xs"
                        style={{ background: color }}
                    />
                    {label}
                </li>
            ))}
        </ul>
    );
}

/** The card a hovered bar opens: each part, then their sum. */
export function ChartTip({
    title,
    items,
    total,
}: {
    title: string;
    items: (ChartKeyItem & { value: string })[];
    total?: string;
}) {
    const { t } = useTranslation();

    return (
        <div className="min-w-40 space-y-1 rounded-lg border bg-background px-3 py-2 text-xs shadow-lg">
            <p className="font-medium">{title}</p>
            {items.map(({ key, label, color, value }) => (
                <p key={key} className="flex items-center gap-2">
                    <span
                        aria-hidden
                        className="size-2.5 rounded-xs"
                        style={{ background: color }}
                    />
                    <span className="text-muted-foreground">{label}</span>
                    <span className="ml-auto font-medium tabular-nums">
                        {value}
                    </span>
                </p>
            ))}
            {total !== undefined && (
                <p className="flex justify-between gap-4 border-t pt-1">
                    <span className="text-muted-foreground">{t('Total')}</span>
                    <span className="font-semibold tabular-nums">{total}</span>
                </p>
            )}
        </div>
    );
}

/** Movement against the period before, green when it is good news. */
export function Change({
    value,
    lowerIsBetter,
}: {
    value: string | null;
    /** Null: neither way is better, as with cost. */
    lowerIsBetter?: boolean | null;
}) {
    if (!value) {
        return null;
    }

    const down = value.startsWith('-');
    const flat = !down && !value.startsWith('+');
    const good = down === Boolean(lowerIsBetter);

    return (
        <span
            className={
                flat || lowerIsBetter === null
                    ? 'font-semibold text-foreground tabular-nums'
                    : good
                      ? 'font-semibold text-success-text tabular-nums'
                      : 'font-semibold text-destructive-text tabular-nums'
            }
        >
            {value}
        </span>
    );
}
