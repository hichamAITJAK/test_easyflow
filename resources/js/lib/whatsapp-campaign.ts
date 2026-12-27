import { useEffect, useState } from 'react';
import { csrfToken } from '@/lib/fulfillment-api';
import { audience as audienceRoute } from '@/routes/whatsapp/campaigns';
import type {
    WhatsAppAudienceCount,
    WhatsAppAudienceFilters,
    WhatsAppAudienceType,
    WhatsAppCampaign,
    WhatsAppCapacity,
    WhatsAppTemplate,
    WhatsAppVariableRule,
    WhatsAppVariableSource,
} from '@/types';

export const formatCount = (value: number) => value.toLocaleString('en-US');

export const variableSources: {
    value: WhatsAppVariableSource;
    label: string;
}[] = [
    { value: 'text', label: 'Same text for everyone' },
    { value: 'first_name', label: 'First name' },
    { value: 'city', label: 'City' },
    { value: 'last_product', label: 'Last product ordered' },
    { value: 'last_store', label: 'Store of the last order' },
];

/** The template's variables, in the order they are read. */
export function templateVariables(template: WhatsAppTemplate): string[] {
    const names = [...template.body.matchAll(/\{\{\s*([a-z_]+)\s*\}\}/g)].map(
        (match) => match[1],
    );

    return [...new Set(names)];
}

/** What each variable starts from when a template is picked. */
export function defaultRule(
    name: string,
    template: WhatsAppTemplate,
    businessName: string,
): WhatsAppVariableRule {
    if (name === 'customer_name') {
        const greetings: Record<string, string> = {
            fr: 'client',
            ar: 'زبوننا',
            en: 'there',
        };

        return {
            source: 'first_name',
            // Meta's own codes (en_US) read as their language.
            text: greetings[template.language.split('_')[0]] ?? '',
        };
    }

    return {
        source: 'text',
        text: name === 'store_name' ? businessName : '',
    };
}

/** Values for the preview: real text where it is fixed, samples elsewhere. */
export function previewValues(
    variables: Record<string, WhatsAppVariableRule>,
    sample: Record<string, string>,
): Record<string, string> {
    const samples: Record<WhatsAppVariableSource, string> = {
        text: '',
        first_name: sample.customer_name,
        city: 'Casablanca',
        last_product: sample.product,
        last_store: sample.store_name,
    };

    return Object.fromEntries(
        Object.entries(variables)
            .map(([name, rule]) => [name, samples[rule.source] || rule.text])
            // An empty one stays visible as {{variable}}.
            .filter(([, value]) => value !== ''),
    );
}

/**
 * How a send spreads over days. `fresh` is for a later date, when today's
 * use of the limit no longer matters.
 */
export function spread(
    recipients: number,
    capacity: WhatsAppCapacity,
    fresh: boolean,
): { days: number; today: number; perDay: number } | null {
    if (capacity.per_day === null || capacity.left === null) {
        return null;
    }

    const today = Math.min(
        recipients,
        fresh ? capacity.per_day : capacity.left,
    );

    return {
        today,
        perDay: capacity.per_day,
        days: 1 + Math.ceil((recipients - today) / capacity.per_day),
    };
}

/** Share of the audience already dealt with, 0 to 100. */
export function campaignProgress(campaign: WhatsAppCampaign): number {
    const total = campaign.recipients_count;

    return total === 0
        ? 0
        : Math.round(((total - campaign.funnel.pending) / total) * 100);
}

type CountResult = {
    key: string;
    counts: WhatsAppAudienceCount | null;
    error: string | null;
};

/**
 * The live recipient count, asked again shortly after the audience stops
 * changing. The previous count stays up meanwhile, marked as loading.
 */
export function useAudienceCount(
    type: WhatsAppAudienceType,
    filters: WhatsAppAudienceFilters,
    file: File | null,
) {
    const [result, setResult] = useState<CountResult | null>(null);
    const key =
        type === 'file'
            ? file
                ? `file:${file.name}:${file.size}:${file.lastModified}`
                : null
            : `customers:${JSON.stringify(filters)}`;

    useEffect(() => {
        if (key === null) {
            return;
        }

        const controller = new AbortController();
        const timer = setTimeout(async () => {
            const body = new FormData();
            body.set('audience_type', type);

            if (type === 'file' && file) {
                body.set('file', file);
            } else {
                filters.cities?.forEach((city) =>
                    body.append('audience[cities][]', city),
                );
                filters.store_ids?.forEach((id) =>
                    body.append('audience[store_ids][]', String(id)),
                );
                body.set('audience[delivered]', filters.delivered ? '1' : '0');
                body.set('audience[last_order]', filters.last_order ?? 'any');
                body.set('audience[days]', String(filters.days || 90));
            }

            let counts: WhatsAppAudienceCount | null = null;
            let error: string | null = null;

            try {
                const response = await fetch(audienceRoute().url, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-XSRF-TOKEN': csrfToken(),
                    },
                    credentials: 'same-origin',
                    body,
                    signal: controller.signal,
                });

                if (response.ok) {
                    counts = (await response.json()) as WhatsAppAudienceCount;
                } else {
                    const problem = (await response
                        .json()
                        .catch(() => null)) as {
                        errors?: Record<string, string[]>;
                    } | null;

                    error =
                        Object.values(problem?.errors ?? {})[0]?.[0] ??
                        'The audience could not be counted. Try again.';
                }
            } catch {
                error = 'The audience could not be counted. Try again.';
            }

            if (!controller.signal.aborted) {
                setResult({ key, counts, error });
            }
        }, 350);

        return () => {
            clearTimeout(timer);
            controller.abort();
        };
        // `key` stands for the type, the filters and the file.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [key]);

    const sameKind = result !== null && result.key.startsWith(`${type}:`);
    const loading = key !== null && result?.key !== key;

    return {
        counts: key !== null && sameKind ? result.counts : null,
        error: !loading && key !== null && sameKind ? result.error : null,
        loading,
    };
}
