import { Plus, X } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { MultiCombobox } from '@/components/ui/multi-combobox';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/hooks/use-translation';
import { confirmationStatusLabels } from '@/lib/order-status';
import {
    choiceLabels,
    newRule,
    opLabels,
    ruleFields,
} from '@/lib/whatsapp-flow';
import type { FlowContext } from '@/lib/whatsapp-flow';
import type { WhatsAppRule, WhatsAppRuleField } from '@/types';

const MAX = 10;

/** Groups of rules: all of a group must hold, any one group is enough. */
export function ConditionEditor({
    groups,
    ctx,
    onChange,
}: {
    groups: WhatsAppRule[][];
    ctx: FlowContext;
    onChange: (groups: WhatsAppRule[][]) => void;
}) {
    const { t } = useTranslation();

    const setGroup = (index: number, group: WhatsAppRule[]) =>
        onChange(
            groups
                .map((g, i) => (i === index ? group : g))
                .filter((g) => g.length > 0),
        );

    const total = groups.flat().length;

    return (
        <div className="space-y-3">
            {groups.map((group, g) => (
                <div key={g} className="space-y-3">
                    {g > 0 && (
                        <p className="text-center text-xs font-medium text-muted-foreground">
                            {t('or')}
                        </p>
                    )}
                    <div className="space-y-3 rounded-lg border p-3">
                        {group.map((rule, r) => (
                            <div key={r} className="space-y-3">
                                {r > 0 && (
                                    <p className="text-xs font-medium text-muted-foreground">
                                        {t('and')}
                                    </p>
                                )}
                                <RuleRow
                                    rule={rule}
                                    ctx={ctx}
                                    onChange={(next) =>
                                        setGroup(
                                            g,
                                            group.map((x, i) =>
                                                i === r ? next : x,
                                            ),
                                        )
                                    }
                                    onRemove={
                                        total > 1
                                            ? () =>
                                                  setGroup(
                                                      g,
                                                      group.filter(
                                                          (_, i) => i !== r,
                                                      ),
                                                  )
                                            : undefined
                                    }
                                />
                            </div>
                        ))}
                        {group.length < MAX && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() =>
                                    setGroup(g, [...group, newRule()])
                                }
                            >
                                <Plus className="size-4" />
                                {t('And…')}
                            </Button>
                        )}
                    </div>
                </div>
            ))}
            {groups.length < MAX && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={() => onChange([...groups, [newRule()]])}
                >
                    <Plus className="size-4" />
                    {t('Or…')}
                </Button>
            )}
        </div>
    );
}

function RuleRow({
    rule,
    ctx,
    onChange,
    onRemove,
}: {
    rule: WhatsAppRule;
    ctx: FlowContext;
    onChange: (rule: WhatsAppRule) => void;
    onRemove?: () => void;
}) {
    const { t } = useTranslation();
    const { ops } = ruleFields[rule.field];

    return (
        <div className="space-y-2">
            <div className="flex items-center gap-2">
                <Select
                    value={rule.field}
                    onValueChange={(field: string) =>
                        onChange(newRule(field as WhatsAppRuleField))
                    }
                >
                    <SelectTrigger
                        className="min-w-0 flex-1"
                        aria-label={t('Condition')}
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {Object.entries(ruleFields).map(([value, field]) => (
                            <SelectItem key={value} value={value}>
                                {t(field.label)}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                {onRemove && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        onClick={onRemove}
                        aria-label={t('Remove this condition')}
                    >
                        <X className="size-4" />
                    </Button>
                )}
            </div>
            <div className="flex items-start gap-2">
                {ops.length > 1 && (
                    <Select
                        value={rule.op}
                        onValueChange={(op: string) =>
                            onChange({ ...rule, op: op as WhatsAppRule['op'] })
                        }
                    >
                        <SelectTrigger
                            className="w-36 shrink-0"
                            aria-label={t('Comparison')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {ops.map((op) => (
                                <SelectItem key={op} value={op}>
                                    {t(opLabels[op])}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                )}
                <div className="min-w-0 flex-1">
                    <RuleValue
                        key={rule.field}
                        rule={rule}
                        ctx={ctx}
                        onChange={(value) => onChange({ ...rule, value })}
                    />
                </div>
            </div>
        </div>
    );
}

function RuleValue({
    rule,
    ctx,
    onChange,
}: {
    rule: WhatsAppRule;
    ctx: FlowContext;
    onChange: (value: WhatsAppRule['value']) => void;
}) {
    const { t } = useTranslation();
    const list = Array.isArray(rule.value) ? rule.value.map(String) : [];

    switch (rule.field) {
        case 'customer_type':
        case 'is_blacklisted':
        case 'customer_replied': {
            const choices =
                rule.field === 'customer_type'
                    ? ['first_time', 'returning']
                    : ['yes', 'no'];

            return (
                <Select value={String(rule.value)} onValueChange={onChange}>
                    <SelectTrigger className="w-full" aria-label={t('Value')}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {choices.map((choice) => (
                            <SelectItem key={choice} value={choice}>
                                {t(choiceLabels[choice])}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            );
        }

        case 'total_amount':
        case 'call_attempts':
            return (
                <Input
                    type="number"
                    min={0}
                    max={rule.field === 'call_attempts' ? 50 : undefined}
                    step={rule.field === 'call_attempts' ? 1 : 'any'}
                    value={String(rule.value)}
                    onChange={(e) =>
                        onChange(
                            e.target.value === '' ? '' : Number(e.target.value),
                        )
                    }
                    aria-label={t('Value')}
                    placeholder={rule.field === 'total_amount' ? 'DH' : ''}
                />
            );

        case 'customer_city':
            return <CityInput value={list} onChange={onChange} />;

        case 'store_id':
            return (
                <MultiCombobox
                    options={ctx.stores.map((s) => ({
                        value: String(s.id),
                        label: s.name,
                    }))}
                    value={list}
                    onChange={(ids) => onChange(ids.map(Number))}
                    placeholder={t('Choose')}
                />
            );

        case 'source_platform':
            return (
                <MultiCombobox
                    options={ctx.sources.map((s) => ({
                        value: s.value,
                        label: t(s.label),
                    }))}
                    value={list}
                    onChange={onChange}
                    placeholder={t('Choose')}
                />
            );

        case 'confirmation_status':
            return (
                <MultiCombobox
                    options={Object.entries(confirmationStatusLabels)
                        .filter(([value]) => value !== 'test_completed')
                        .map(([value, label]) => ({ value, label: t(label) }))}
                    value={list}
                    onChange={onChange}
                    placeholder={t('Choose')}
                />
            );
    }
}

/** Keeps the text as typed; the rule gets the cities in it. */
function CityInput({
    value,
    onChange,
}: {
    value: string[];
    onChange: (cities: string[]) => void;
}) {
    const { t } = useTranslation();
    const [text, setText] = useState(value.join(', '));

    return (
        <Input
            value={text}
            onChange={(e) => {
                setText(e.target.value);
                onChange(
                    e.target.value
                        .split(',')
                        .map((city) => city.trim())
                        .filter(Boolean),
                );
            }}
            placeholder="Casablanca, Rabat"
            aria-label={t('Cities, separated by commas')}
        />
    );
}
