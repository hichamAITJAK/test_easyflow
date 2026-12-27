import type { WhatsAppTemplate, WhatsAppTemplateCategory } from '@/types';

/** The languages a template can be written in, in their own words. */
export const templateLanguages: Record<string, string> = {
    fr: 'Français',
    ar: 'العربية',
    en: 'English',
};

/** An imported template may use another code, such as en_US. */
export const languageLabel = (code: string): string =>
    templateLanguages[code] ?? code;

export const isRtl = (language: string): boolean => language.startsWith('ar');

export const templateCategories: Record<WhatsAppTemplateCategory, string> = {
    utility: 'Utility',
    marketing: 'Marketing',
};

export type TemplateFilters = {
    search: string;
    status: WhatsAppTemplate['status'] | 'all';
    category: string;
    language: string;
    usage: string;
    sort: string;
};

export const noFilters: Omit<TemplateFilters, 'sort'> = {
    search: '',
    status: 'all',
    category: 'all',
    language: 'all',
    usage: 'all',
};

export function filterTemplates(
    templates: WhatsAppTemplate[],
    usedBy: Record<string, string[]>,
    filters: TemplateFilters,
): WhatsAppTemplate[] {
    const words = filters.search.trim().toLowerCase();

    return templates
        .filter(
            (tpl) =>
                (filters.status === 'all' || tpl.status === filters.status) &&
                (filters.category === 'all' ||
                    tpl.category === filters.category) &&
                (filters.language === 'all' ||
                    tpl.language === filters.language) &&
                (filters.usage === 'all' ||
                    (filters.usage === 'used') === tpl.id in usedBy) &&
                [tpl.name, tpl.header_text, tpl.body, tpl.footer]
                    .join(' ')
                    .toLowerCase()
                    .includes(words),
        )
        .sort((a, b) =>
            filters.sort === 'name'
                ? a.name.localeCompare(b.name)
                : (b.updated_at ?? '').localeCompare(a.updated_at ?? '') ||
                  a.name.localeCompare(b.name),
        );
}
