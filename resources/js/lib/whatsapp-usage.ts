import type { Locale, WhatsAppPriceCategory } from '@/types';

/** Meta's invoice is in dollars; prices of a cent or so keep four digits. */
export const formatUsd = (value: number) =>
    value.toLocaleString('en-US', {
        style: 'currency',
        currency: 'USD',
        maximumFractionDigits: value > 0 && value < 0.1 ? 4 : 2,
    });

export const formatPercent = (ratio: number, digits = 0) =>
    `${(ratio * 100).toLocaleString('en-US', { maximumFractionDigits: digits })}%`;

export const share = (part: number, whole: number) =>
    whole > 0 ? part / whole : 0;

export const priceCategories: Record<
    WhatsAppPriceCategory,
    { label: string; light: string; dark: string }
> = {
    utility: { label: 'Utility', light: '#009588', dark: '#1fa392' },
    marketing: { label: 'Marketing', light: '#f2602f', dark: '#e8623a' },
    service: { label: 'Bot answers', light: '#7c4a9e', dark: '#a873bd' },
};

/** The same colour outside the chart, in either theme. */
export const categoryColor = (category: WhatsAppPriceCategory) =>
    `light-dark(${priceCategories[category].light}, ${priceCategories[category].dark})`;

/**
 * A day or an hour the server already put on the merchant's clock. It is
 * read and written as UTC so no other clock moves it.
 */
export const formatLocal = (
    value: string,
    locale: Locale,
    options: Intl.DateTimeFormatOptions,
) =>
    new Date(value.length > 10 ? `${value}Z` : value).toLocaleString(
        locale === 'fr' ? 'fr-FR' : 'en-GB',
        { ...options, timeZone: 'UTC' },
    );

/** "+12%" against the period before; null when there was nothing then. */
export const formatChange = (now: number, before: number): string | null =>
    before > 0 ? signed(((now - before) / before) * 100, '%') : null;

export const signed = (value: number, unit = '') => {
    const rounded = Math.round(value * 10) / 10;

    return `${rounded > 0 ? '+' : ''}${rounded.toLocaleString('en-US')}${unit}`;
};

const agoUnits: [Intl.RelativeTimeFormatUnit, number][] = [
    ['day', 86400],
    ['hour', 3600],
    ['minute', 60],
];

export const formatAgo = (iso: string, locale: Locale): string => {
    const seconds = (new Date(iso).getTime() - Date.now()) / 1000;
    const [unit, size] =
        agoUnits.find(([, s]) => Math.abs(seconds) >= s) ?? agoUnits[2];

    return new Intl.RelativeTimeFormat(locale === 'fr' ? 'fr-FR' : 'en-GB', {
        numeric: 'auto',
    }).format(Math.round(seconds / size), unit);
};
