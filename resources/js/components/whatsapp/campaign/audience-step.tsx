import { FileSpreadsheet, Users } from 'lucide-react';
import { useMemo } from 'react';
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
    FieldTitle,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { MultiCombobox } from '@/components/ui/multi-combobox';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/hooks/use-translation';
import { formatCount } from '@/lib/whatsapp-campaign';
import type { WhatsAppAudienceFilters, WhatsAppAudienceType } from '@/types';

const kinds = [
    {
        value: 'customers',
        icon: Users,
        title: 'My customers',
        description: 'Everyone who ordered from you, with filters.',
    },
    {
        value: 'file',
        icon: FileSpreadsheet,
        title: 'A list I upload',
        description: 'A CSV with a phone column. Name and city are optional.',
    },
] as const;

/** Step 2: who receives it. */
export function AudienceStep({
    type,
    onType,
    filters,
    onFilters,
    savedListSize,
    onFile,
    stores,
    cities,
    error,
}: {
    type: WhatsAppAudienceType;
    onType: (type: WhatsAppAudienceType) => void;
    filters: WhatsAppAudienceFilters;
    onFilters: (filters: WhatsAppAudienceFilters) => void;
    /** People in the list saved with this draft, when there is one. */
    savedListSize: number;
    onFile: (file: File | null) => void;
    stores: { id: number; name: string }[];
    cities: string[];
    error: string | null;
}) {
    const { t } = useTranslation();
    const lastOrder = filters.last_order ?? 'any';
    const set = (changes: Partial<WhatsAppAudienceFilters>) =>
        onFilters({ ...filters, ...changes });
    const cityOptions = useMemo(
        () => cities.map((city) => ({ value: city, label: city })),
        [cities],
    );

    return (
        <FieldGroup>
            <RadioGroup
                value={type}
                onValueChange={(value: string) =>
                    onType(value as WhatsAppAudienceType)
                }
                className="grid gap-3 sm:grid-cols-2"
                aria-label={t('Audience')}
            >
                {kinds.map((kind) => (
                    <FieldLabel key={kind.value} htmlFor={`kind_${kind.value}`}>
                        <Field orientation="horizontal">
                            <FieldContent>
                                <FieldTitle>
                                    <kind.icon className="size-4 text-muted-foreground" />
                                    {t(kind.title)}
                                </FieldTitle>
                                <FieldDescription>
                                    {t(kind.description)}
                                </FieldDescription>
                            </FieldContent>
                            <RadioGroupItem
                                id={`kind_${kind.value}`}
                                value={kind.value}
                            />
                        </Field>
                    </FieldLabel>
                ))}
            </RadioGroup>

            {type === 'customers' ? (
                <>
                    <div className="grid gap-5 sm:grid-cols-2">
                        <Field>
                            <FieldLabel htmlFor="audience_cities">
                                {t('City')}
                            </FieldLabel>
                            <MultiCombobox
                                id="audience_cities"
                                options={cityOptions}
                                value={filters.cities ?? []}
                                onChange={(value) => set({ cities: value })}
                                placeholder={t('All cities')}
                                searchPlaceholder={t('Search')}
                                emptyMessage={t('No results found.')}
                            />
                        </Field>
                        <Field>
                            <FieldLabel htmlFor="audience_stores">
                                {t('Ordered from')}
                            </FieldLabel>
                            <MultiCombobox
                                id="audience_stores"
                                options={stores.map((store) => ({
                                    value: String(store.id),
                                    label: store.name,
                                }))}
                                value={(filters.store_ids ?? []).map(String)}
                                onChange={(value) =>
                                    set({ store_ids: value.map(Number) })
                                }
                                placeholder={t('All stores')}
                                searchPlaceholder={t('Search')}
                                emptyMessage={t('No results found.')}
                            />
                        </Field>
                    </div>

                    <Field>
                        <FieldLabel htmlFor="audience_last_order">
                            {t('Last order')}
                        </FieldLabel>
                        <div className="flex flex-wrap items-center gap-2">
                            <Select
                                value={lastOrder}
                                onValueChange={(value: string) =>
                                    set({
                                        last_order:
                                            value as WhatsAppAudienceFilters['last_order'],
                                    })
                                }
                            >
                                <SelectTrigger
                                    id="audience_last_order"
                                    className="w-56"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="any">
                                        {t('Any time')}
                                    </SelectItem>
                                    <SelectItem value="within">
                                        {t('In the last')}
                                    </SelectItem>
                                    <SelectItem value="before">
                                        {t('Nothing for more than')}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            {lastOrder !== 'any' && (
                                <>
                                    <Input
                                        type="number"
                                        min={1}
                                        max={3650}
                                        value={filters.days || ''}
                                        onChange={(e) =>
                                            set({
                                                days: Math.min(
                                                    3650,
                                                    Number(e.target.value),
                                                ),
                                            })
                                        }
                                        className="w-24 tabular-nums"
                                        aria-label={t('Number of days')}
                                    />
                                    <span className="text-sm text-muted-foreground">
                                        {t('days')}
                                    </span>
                                </>
                            )}
                        </div>
                    </Field>

                    <Field orientation="horizontal">
                        <FieldContent>
                            <FieldLabel htmlFor="audience_delivered">
                                {t('Only customers who received an order')}
                            </FieldLabel>
                            <FieldDescription>
                                {t(
                                    'Leaves out people whose parcels never arrived or came back.',
                                )}
                            </FieldDescription>
                        </FieldContent>
                        <Switch
                            id="audience_delivered"
                            checked={filters.delivered ?? false}
                            onCheckedChange={(delivered: boolean) =>
                                set({ delivered })
                            }
                        />
                    </Field>
                    <FieldError errors={[{ message: error ?? undefined }]} />
                </>
            ) : (
                <Field data-invalid={Boolean(error) || undefined}>
                    <FieldLabel htmlFor="audience_file">
                        {t('CSV file')}
                    </FieldLabel>
                    <Input
                        id="audience_file"
                        type="file"
                        accept=".csv,text/csv"
                        onChange={(e) => onFile(e.target.files?.[0] ?? null)}
                        aria-invalid={Boolean(error) || undefined}
                    />
                    <FieldDescription>
                        {savedListSize > 0
                            ? t(
                                  'This draft keeps its list of :count people. Choose a file to replace it.',
                                  { count: formatCount(savedListSize) },
                              )
                            : t(
                                  'Moroccan mobile numbers, up to 10,000 rows. Only write to people who agreed to hear from you.',
                              )}
                    </FieldDescription>
                    <FieldError errors={[{ message: error ?? undefined }]} />
                </Field>
            )}
        </FieldGroup>
    );
}
