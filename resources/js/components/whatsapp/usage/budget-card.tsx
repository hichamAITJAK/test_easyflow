import { router } from '@inertiajs/react';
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
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import {
    InputGroup,
    InputGroupAddon,
    InputGroupInput,
} from '@/components/ui/input-group';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { formatLocal, formatUsd } from '@/lib/whatsapp-usage';
import { budget as saveBudget } from '@/routes/whatsapp/usage';
import type { WhatsAppBudget } from '@/types';

/** This month against the amount the business set for itself. */
export function BudgetCard({ budget }: { budget: WhatsAppBudget }) {
    const { t, locale } = useTranslation();
    const { limit, spent, projected } = budget;
    const [value, setValue] = useState(limit === null ? '' : String(limit));
    const [error, setError] = useState<string>();
    const [saving, setSaving] = useState(false);
    const over = limit !== null && spent >= limit;
    const close = limit !== null && !over && projected > limit;
    const day = (date: string) =>
        formatLocal(date, locale, { day: 'numeric', month: 'long' });

    const save = (event: React.FormEvent) => {
        event.preventDefault();
        router.put(
            saveBudget().url,
            { budget: value.trim() === '' ? null : value.trim() },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onError: (errors) => setError(errors.budget),
                onSuccess: () => setError(undefined),
            },
        );
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Budget this month')}</CardTitle>
                <CardDescription>
                    {t('All numbers and stores together')}
                </CardDescription>
            </CardHeader>
            <CardContent className="flex flex-1 flex-col gap-4">
                <p>
                    <span className="text-2xl font-semibold tabular-nums">
                        {formatUsd(spent)}
                    </span>{' '}
                    <span className="text-muted-foreground">
                        {limit !== null
                            ? t('spent of :limit', { limit: formatUsd(limit) })
                            : t('spent so far')}
                    </span>
                </p>
                {limit !== null && (
                    <>
                        <div
                            role="progressbar"
                            aria-label={t('Budget used')}
                            aria-valuemin={0}
                            aria-valuemax={100}
                            aria-valuenow={Math.min(
                                100,
                                Math.round((spent / limit) * 100),
                            )}
                            className="relative h-2.5 overflow-hidden rounded-full bg-muted"
                        >
                            <span
                                className={cn(
                                    'absolute inset-y-0 left-0 rounded-full',
                                    close ? 'bg-warning/45' : 'bg-primary/25',
                                )}
                                style={{
                                    width: `${Math.min(100, (projected / limit) * 100)}%`,
                                }}
                            />
                            <span
                                className={cn(
                                    'absolute inset-y-0 left-0 rounded-full',
                                    over ? 'bg-destructive' : 'bg-primary',
                                )}
                                style={{
                                    width: `${Math.min(100, (spent / limit) * 100)}%`,
                                }}
                            />
                        </div>
                        <p
                            className={cn(
                                'rounded-lg px-3 py-2',
                                over
                                    ? 'bg-destructive/10'
                                    : close
                                      ? 'bg-warning/15'
                                      : 'bg-success/10',
                            )}
                        >
                            {over
                                ? t(
                                      'The budget is spent. Messages keep going out.',
                                  )
                                : close && budget.passes_on
                                  ? t(
                                        'At this pace the budget runs out on :date.',
                                        { date: day(budget.passes_on) },
                                    )
                                  : t('On track to stay within the budget.')}
                        </p>
                    </>
                )}
                <p className="text-muted-foreground">
                    {t('Expected by :date: :amount', {
                        date: day(budget.ends_on),
                        amount: formatUsd(projected),
                    })}
                </p>
                <form onSubmit={save} className="mt-auto">
                    <Field data-invalid={Boolean(error) || undefined}>
                        <FieldLabel htmlFor="budget">
                            {t('Monthly budget')}
                        </FieldLabel>
                        <div className="flex gap-2">
                            <InputGroup>
                                <InputGroupAddon>$</InputGroupAddon>
                                <InputGroupInput
                                    id="budget"
                                    type="number"
                                    inputMode="decimal"
                                    min={1}
                                    step="0.01"
                                    value={value}
                                    onChange={(e) => setValue(e.target.value)}
                                    placeholder={t('No budget')}
                                    aria-invalid={Boolean(error) || undefined}
                                />
                            </InputGroup>
                            <Button
                                type="submit"
                                variant="outline"
                                disabled={saving}
                            >
                                {saving && <Spinner />}
                                {t('Save')}
                            </Button>
                        </div>
                        <FieldDescription>
                            {t(
                                'It warns you here and never stops a message. Leave it empty for no budget.',
                            )}
                        </FieldDescription>
                        <FieldError errors={[{ message: error }]} />
                    </Field>
                </form>
            </CardContent>
        </Card>
    );
}
