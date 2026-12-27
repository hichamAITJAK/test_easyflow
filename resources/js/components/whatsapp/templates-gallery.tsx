import { router } from '@inertiajs/react';
import { Download, FileText, Plus, Search, Send } from 'lucide-react';
import { useState } from 'react';
import {
    PILL_TABS_COUNT,
    PILL_TABS_LIST,
    PILL_TABS_TRIGGER,
} from '@/components/pill-tabs';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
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
    InputGroup,
    InputGroupAddon,
    InputGroupInput,
} from '@/components/ui/input-group';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { TemplateCard } from '@/components/whatsapp/template-card';
import { TemplateDialog } from '@/components/whatsapp/template-dialog';
import {
    TemplateStatusDot,
    templateStatusLabels,
} from '@/components/whatsapp/template-status-badge';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import {
    filterTemplates,
    languageLabel,
    noFilters,
    templateCategories,
} from '@/lib/whatsapp-template';
import type { TemplateFilters } from '@/lib/whatsapp-template';
import {
    destroy as destroyTemplate,
    importMethod as importTemplates,
    submitAll,
} from '@/routes/whatsapp/templates';
import type { WhatsAppTemplate, WhatsAppTemplateStatus } from '@/types';

/**
 * Templates (UC-W2) as the messages customers get, with Meta's verdict
 * on each, filters to find one, and the editor.
 */
export function TemplatesGallery({
    templates,
    variables,
    sample,
    usedBy,
    accountId,
}: {
    templates: WhatsAppTemplate[];
    variables: string[];
    sample: Record<string, string>;
    /** Template id → names of what sends it. */
    usedBy: Record<string, string[]>;
    /** The number new templates are created on. */
    accountId: number;
}) {
    const { t } = useTranslation();
    const [filters, setFilters] = useState<TemplateFilters>({
        ...noFilters,
        sort: 'recent',
    });
    const [editing, setEditing] = useState<WhatsAppTemplate | null>(null);
    const [open, setOpen] = useState(false);
    const [deleting, setDeleting] = useState<WhatsAppTemplate | null>(null);
    const [importing, setImporting] = useState(false);
    const [sendingAll, setSendingAll] = useState(false);

    const count = (status: WhatsAppTemplateStatus) =>
        templates.filter((tpl) => tpl.status === status).length;
    const drafts = count('draft');
    const shown = filterTemplates(templates, usedBy, filters);
    const filtered = (
        Object.keys(noFilters) as (keyof typeof noFilters)[]
    ).some((key) => filters[key] !== noFilters[key]);

    // Meta rarely disables a template: its tab only shows when it did.
    const statuses = (
        Object.keys(templateStatusLabels) as WhatsAppTemplateStatus[]
    ).filter((status) => status !== 'disabled' || count(status) > 0);

    const set = (key: keyof TemplateFilters) => (value: string) =>
        setFilters((f) => ({ ...f, [key]: value }));
    const clear = () => setFilters((f) => ({ ...f, ...noFilters }));

    const importFromMeta = () =>
        router.post(
            importTemplates().url,
            { whatsapp_account_id: accountId },
            {
                preserveScroll: true,
                onStart: () => setImporting(true),
                onFinish: () => setImporting(false),
            },
        );

    const edit = (template: WhatsAppTemplate | null) => {
        setEditing(template);
        setOpen(true);
    };

    return (
        <>
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="min-w-0 flex-1 basis-80 space-y-1">
                    <h1 className="text-xl font-semibold tracking-tight">
                        {t('Templates')}
                    </h1>
                    <p className="max-w-[70ch] text-sm text-muted-foreground">
                        {t(
                            'Meta-approved messages your number may start a conversation with. The ready-made automations use the ones below.',
                        )}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={importing}
                        title={t(
                            'Bring in templates Meta has already approved',
                        )}
                        onClick={importFromMeta}
                    >
                        {importing ? <Spinner /> : <Download />}
                        {t('Import from Meta')}
                    </Button>
                    {drafts > 0 && (
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setSendingAll(true)}
                        >
                            <Send />
                            {t('Send drafts to Meta')} ({drafts})
                        </Button>
                    )}
                    <Button type="button" onClick={() => edit(null)}>
                        <Plus />
                        {t('New template')}
                    </Button>
                </div>
            </div>

            {templates.length === 0 ? (
                <Empty className="border py-14">
                    <EmptyHeader>
                        <EmptyMedia variant="icon">
                            <FileText />
                        </EmptyMedia>
                        <EmptyTitle>{t('No template yet')}</EmptyTitle>
                        <EmptyDescription>
                            {t(
                                'Write the message a customer receives when an order arrives.',
                            )}
                        </EmptyDescription>
                    </EmptyHeader>
                </Empty>
            ) : (
                <div className="space-y-4">
                    <div
                        role="group"
                        aria-label={t('Filters')}
                        className="flex flex-wrap items-center gap-2 rounded-xl border bg-card p-3"
                    >
                        <InputGroup className="flex-1 basis-52 sm:max-w-72">
                            <InputGroupAddon>
                                <Search />
                            </InputGroupAddon>
                            <InputGroupInput
                                type="search"
                                value={filters.search}
                                onChange={(e) => set('search')(e.target.value)}
                                placeholder={t('Search by name or text')}
                                aria-label={t('Search by name or text')}
                            />
                        </InputGroup>
                        <Tabs
                            value={filters.status}
                            onValueChange={set('status')}
                            className="max-w-full"
                        >
                            <TabsList
                                className={PILL_TABS_LIST}
                                aria-label={t('Status')}
                            >
                                <TabsTrigger
                                    value="all"
                                    className={PILL_TABS_TRIGGER}
                                >
                                    {t('All')}
                                    <span className={PILL_TABS_COUNT}>
                                        {templates.length}
                                    </span>
                                </TabsTrigger>
                                {statuses.map((status) => (
                                    <TabsTrigger
                                        key={status}
                                        value={status}
                                        className={PILL_TABS_TRIGGER}
                                    >
                                        <TemplateStatusDot status={status} />
                                        {t(templateStatusLabels[status])}
                                        <span className={PILL_TABS_COUNT}>
                                            {count(status)}
                                        </span>
                                    </TabsTrigger>
                                ))}
                            </TabsList>
                        </Tabs>
                        <div className="flex flex-1 flex-wrap justify-end gap-2">
                            <FilterSelect
                                label={t('Category')}
                                value={filters.category}
                                onChange={set('category')}
                                options={[
                                    ['all', t('All categories')],
                                    ...Object.entries(templateCategories).map(
                                        ([value, label]): [string, string] => [
                                            value,
                                            t(label),
                                        ],
                                    ),
                                ]}
                            />
                            <FilterSelect
                                label={t('Language')}
                                value={filters.language}
                                onChange={set('language')}
                                options={[
                                    ['all', t('All languages')],
                                    ...[
                                        ...new Set(
                                            templates.map(
                                                (tpl) => tpl.language,
                                            ),
                                        ),
                                    ].map((code): [string, string] => [
                                        code,
                                        languageLabel(code),
                                    ]),
                                ]}
                            />
                            <FilterSelect
                                label={t('Usage')}
                                value={filters.usage}
                                onChange={set('usage')}
                                options={[
                                    ['all', t('Used or not')],
                                    ['used', t('Used')],
                                    ['unused', t('Not used')],
                                ]}
                            />
                        </div>
                    </div>

                    <div className="flex min-h-9 flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <span aria-live="polite">
                            {shown.length === 1
                                ? t('1 template')
                                : t(':count templates', {
                                      count: shown.length,
                                  })}
                        </span>
                        {filtered && (
                            <Button
                                type="button"
                                variant="link"
                                size="sm"
                                className="px-1"
                                onClick={clear}
                            >
                                {t('Clear filters')}
                            </Button>
                        )}
                        <div className="ml-auto">
                            <FilterSelect
                                label={t('Sort')}
                                value={filters.sort}
                                onChange={set('sort')}
                                neutral
                                options={[
                                    ['recent', t('Recently updated')],
                                    ['name', t('Name A–Z')],
                                ]}
                            />
                        </div>
                    </div>

                    {shown.length === 0 ? (
                        <Empty className="border py-14">
                            <EmptyHeader>
                                <EmptyTitle>
                                    {t('No template matches')}
                                </EmptyTitle>
                                <EmptyDescription>
                                    {t(
                                        'Try another status or clear the filters.',
                                    )}
                                </EmptyDescription>
                            </EmptyHeader>
                            <EmptyContent>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={clear}
                                >
                                    {t('Clear filters')}
                                </Button>
                            </EmptyContent>
                        </Empty>
                    ) : (
                        <ul className="grid grid-cols-[repeat(auto-fill,minmax(min(100%,19rem),1fr))] gap-4">
                            {shown.map((template) => (
                                <li key={template.id} className="min-w-0">
                                    <TemplateCard
                                        template={template}
                                        sample={sample}
                                        usedBy={usedBy[template.id] ?? []}
                                        onEdit={() => edit(template)}
                                        onDelete={() => setDeleting(template)}
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}

            <TemplateDialog
                open={open}
                onOpenChange={setOpen}
                template={editing}
                variables={variables}
                sample={sample}
                accountId={accountId}
            />

            <AlertDialog open={sendingAll} onOpenChange={setSendingAll}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('Send :count drafts to Meta?', {
                                count: drafts,
                            })}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t(
                                'Read them first: while Meta reviews a template you cannot change it. No customer receives anything.',
                            )}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>{t('Cancel')}</AlertDialogCancel>
                        <AlertDialogAction
                            onClick={() =>
                                router.post(
                                    submitAll().url,
                                    { whatsapp_account_id: accountId },
                                    { preserveScroll: true },
                                )
                            }
                        >
                            {t('Send to Meta')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>

            <AlertDialog
                open={deleting !== null}
                onOpenChange={(o) => !o && setDeleting(null)}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('Delete ":name"?', {
                                name: deleting?.name ?? '',
                            })}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {deleting && deleting.id in usedBy
                                ? t(
                                      'Auto-confirmation or an automation uses this template and will stop sending until you pick another.',
                                  )
                                : t(
                                      'It is removed from Meta too. Messages already sent are not affected.',
                                  )}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>{t('Keep')}</AlertDialogCancel>
                        <AlertDialogAction
                            className="bg-destructive text-white hover:bg-destructive/90"
                            onClick={() => {
                                if (deleting) {
                                    router.delete(
                                        destroyTemplate(deleting.id).url,
                                        { preserveScroll: true },
                                    );
                                }

                                setDeleting(null);
                            }}
                        >
                            {t('Delete')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </>
    );
}

function FilterSelect({
    label,
    value,
    onChange,
    options,
    neutral = false,
}: {
    label: string;
    value: string;
    onChange: (value: string) => void;
    options: [value: string, label: string][];
    /** Sorting is always set, so it never looks switched on. */
    neutral?: boolean;
}) {
    return (
        <Select value={value} onValueChange={onChange}>
            <SelectTrigger
                aria-label={label}
                className={cn(
                    'max-sm:flex-1',
                    !neutral &&
                        value !== 'all' &&
                        'border-primary/30 bg-primary/8 font-medium',
                )}
            >
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                {options.map(([option, text]) => (
                    <SelectItem key={option} value={option}>
                        {text}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}
