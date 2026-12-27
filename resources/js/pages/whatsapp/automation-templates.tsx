import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, LayoutGrid, List, Search, Workflow } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyTitle,
} from '@/components/ui/empty';
import {
    InputGroup,
    InputGroupAddon,
    InputGroupInput,
} from '@/components/ui/input-group';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { CategoryTabs } from '@/components/whatsapp/flow/category-tabs';
import type { CategoryChoice } from '@/components/whatsapp/flow/category-tabs';
import {
    FlowPreview,
    FlowSpark,
    StepIconStack,
} from '@/components/whatsapp/flow/flow-drawing';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import { cn } from '@/lib/utils';
import { categoryLabels, flowCategory, recipeState } from '@/lib/whatsapp-flow';
import type { FlowCategory } from '@/lib/whatsapp-flow';
import {
    create as createAutomation,
    edit as editAutomation,
    index as automationsIndex,
} from '@/routes/whatsapp/automations';
import type {
    WhatsAppAccount,
    WhatsAppAccountSummary,
    WhatsAppFlow,
    WhatsAppRecipe,
    WhatsAppTemplate,
} from '@/types';

type Item = {
    recipe: WhatsAppRecipe;
    /** The number's own copy of it. */
    installedId: number | null;
    flow: WhatsAppFlow;
    category: FlowCategory;
    state: keyof typeof states;
    /** The Meta template it sends, if it sends one. */
    template: string | null;
};

const states = {
    ready: {
        label: 'Ready to use',
        className: 'bg-success/12 text-success-text',
    },
    unapproved: {
        label: 'Template not approved yet',
        className: 'bg-warning/20 text-warning-text',
    },
    no_template: {
        label: 'Template to choose',
        className: 'bg-muted text-muted-foreground',
    },
    incomplete: {
        label: 'Text to complete',
        className: 'bg-muted text-muted-foreground',
    },
} as const;

/** The ready-made automations: see the flow, pick it, make it yours. */
export default function AutomationTemplates({
    account,
    accounts,
    templates,
    recipes,
    installed,
}: {
    account: WhatsAppAccount;
    accounts: WhatsAppAccountSummary[];
    templates: WhatsAppTemplate[];
    recipes: WhatsAppRecipe[];
    /** Recipe key → automation id. */
    installed: Record<string, number>;
}) {
    const { t } = useTranslation();
    const [category, setCategory] = useState<CategoryChoice>('all');
    const [search, setSearch] = useState('');
    const [view, setView] = useState<'grid' | 'list'>('grid');

    const items = useMemo(
        () =>
            recipes.map((recipe): Item => {
                const { flow } = recipe;
                const send = flow.nodes.find(
                    (n) =>
                        n.type === 'action' &&
                        n.data.action === 'send_template',
                );
                const id =
                    send?.type === 'action' &&
                    send.data.action === 'send_template'
                        ? send.data.template_id
                        : null;

                const state = recipeState(flow, templates);

                return {
                    recipe,
                    installedId: installed[recipe.key] ?? null,
                    flow,
                    category: flowCategory(flow),
                    state:
                        state === 'incomplete' && send && id === null
                            ? 'no_template'
                            : state,
                    template:
                        templates.find((tpl) => tpl.id === id)?.name ?? null,
                };
            }),
        [templates, recipes, installed],
    );

    const words = search.trim().toLowerCase();
    const shown = items.filter(
        ({ recipe, category: own }) =>
            (category === 'all' || own === category) &&
            `${t(recipe.name)} ${t(recipe.description)}`
                .toLowerCase()
                .includes(words),
    );

    return (
        <WhatsAppLayout account={account} accounts={accounts}>
            <Head title={t('Ready-made automations')} />

            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="min-w-0 flex-1 basis-72 space-y-1">
                    <h1 className="text-xl font-semibold tracking-tight">
                        {t('Ready-made automations')}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {t('Pick one, check its texts, and switch it on.')}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button asChild variant="outline">
                        <Link
                            href={automationsIndex({
                                query: { account: account.id },
                            })}
                        >
                            <ArrowLeft className="size-4" />
                            {t('Back to my automations')}
                        </Link>
                    </Button>
                    <Button asChild>
                        <Link
                            href={createAutomation({
                                query: { account: account.id },
                            })}
                        >
                            <Workflow className="size-4" />
                            {t('Empty canvas')}
                        </Link>
                    </Button>
                </div>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-3">
                <CategoryTabs
                    value={category}
                    categories={items.map((item) => item.category)}
                    onChange={setCategory}
                />
                <div className="flex flex-1 items-center justify-end gap-2">
                    <InputGroup className="max-w-72">
                        <InputGroupAddon>
                            <Search />
                        </InputGroupAddon>
                        <InputGroupInput
                            type="search"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder={t('Search an automation')}
                            aria-label={t('Search an automation')}
                        />
                    </InputGroup>
                    <ToggleGroup
                        type="single"
                        variant="outline"
                        spacing={0}
                        value={view}
                        onValueChange={(next: string) => {
                            if (next === 'grid' || next === 'list') {
                                setView(next);
                            }
                        }}
                        aria-label={t('View as')}
                    >
                        <ToggleGroupItem value="grid" aria-label={t('Grid')}>
                            <LayoutGrid />
                        </ToggleGroupItem>
                        <ToggleGroupItem value="list" aria-label={t('List')}>
                            <List />
                        </ToggleGroupItem>
                    </ToggleGroup>
                </div>
            </div>

            {shown.length === 0 ? (
                <Empty className="border py-14">
                    <EmptyHeader>
                        <EmptyTitle>{t('No automation matches')}</EmptyTitle>
                        <EmptyDescription>
                            {t('Try another word or category.')}
                        </EmptyDescription>
                    </EmptyHeader>
                </Empty>
            ) : (
                <ul
                    className={
                        view === 'grid'
                            ? 'grid gap-4 md:grid-cols-2 xl:grid-cols-3'
                            : 'divide-y overflow-hidden rounded-xl border bg-card'
                    }
                >
                    {shown.map((item) => (
                        <li key={item.recipe.key}>
                            <Link
                                href={
                                    item.installedId
                                        ? editAutomation(item.installedId)
                                        : createAutomation({
                                              query: {
                                                  account: account.id,
                                                  recipe: item.recipe.key,
                                              },
                                          })
                                }
                                className={cn(
                                    'group outline-none focus-visible:ring-3 focus-visible:ring-ring/50',
                                    view === 'grid'
                                        ? 'flex h-full flex-col overflow-hidden rounded-2xl border bg-muted/60 transition-[border-color,box-shadow] duration-150 hover:border-foreground/25 hover:shadow-md'
                                        : 'flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 hover:bg-accent/50 focus-visible:ring-inset',
                                )}
                            >
                                {view === 'grid' ? (
                                    <CardBody item={item} />
                                ) : (
                                    <RowBody item={item} />
                                )}
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </WhatsAppLayout>
    );
}

function CardBody({ item }: { item: Item }) {
    const { t } = useTranslation();
    const steps = item.flow.nodes.length - 1;

    return (
        <>
            <span className="flex flex-1 flex-col overflow-hidden rounded-2xl border-b bg-card">
                <span className="relative block border-b">
                    <FlowPreview flow={item.flow} className="h-44" />
                    <Badge
                        variant="outline"
                        className="absolute top-3 left-3 bg-card"
                    >
                        {t(categoryLabels[item.category])}
                    </Badge>
                    {item.recipe.starter && (
                        <Badge className="absolute top-3 right-3">
                            {t('Start here')}
                        </Badge>
                    )}
                </span>
                <span className="flex flex-1 flex-col gap-1.5 p-4">
                    <span className="flex items-start justify-between gap-3">
                        <span className="font-medium text-balance group-hover:underline">
                            {t(item.recipe.name)}
                        </span>
                        <StepIconStack flow={item.flow} max={3} />
                    </span>
                    <span className="text-sm text-muted-foreground">
                        {t(item.recipe.description)}
                    </span>
                </span>
            </span>
            <span className="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-xs text-muted-foreground">
                <span className="min-w-0">
                    <span className="block font-medium text-foreground">
                        {steps === 1
                            ? t('1 step')
                            : t(':count steps', { count: steps })}
                    </span>
                    <Needs item={item} />
                </span>
                <StateBadge state={item.state} />
            </span>
        </>
    );
}

function RowBody({ item }: { item: Item }) {
    const { t } = useTranslation();

    return (
        <>
            <FlowSpark flow={item.flow} className="max-sm:hidden" />
            <span className="min-w-0 flex-1 basis-56">
                <span className="block text-sm font-medium group-hover:underline">
                    {t(item.recipe.name)}
                </span>
                <span className="block text-sm text-muted-foreground">
                    {t(item.recipe.description)}
                </span>
            </span>
            <span className="flex items-center gap-3">
                <Badge variant="outline">
                    {t(categoryLabels[item.category])}
                </Badge>
                <StateBadge state={item.state} />
            </span>
        </>
    );
}

function Needs({ item }: { item: Item }) {
    const { t } = useTranslation();
    const sends = item.flow.nodes.some(
        (n) => n.type === 'action' && n.data.action === 'send_template',
    );

    if (!sends) {
        return <>{t('No Meta approval needed')}</>;
    }

    return (
        <>
            {item.template
                ? t('Uses the template :name', { name: item.template })
                : t('No template chosen')}
        </>
    );
}

function StateBadge({ state }: { state: Item['state'] }) {
    const { t } = useTranslation();

    return (
        <Badge className={states[state].className}>
            {t(states[state].label)}
        </Badge>
    );
}
