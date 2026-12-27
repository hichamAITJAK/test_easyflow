// TanStack Table mutates behind a stable reference: see data-table.tsx.
'use no memo';

import { Link, router } from '@inertiajs/react';
import {
    getCoreRowModel,
    getFilteredRowModel,
    getPaginationRowModel,
    getSortedRowModel,
    useReactTable,
} from '@tanstack/react-table';
import type { ColumnDef, VisibilityState } from '@tanstack/react-table';
import {
    ArrowRight,
    ChevronDown,
    LayoutTemplate,
    ListChecks,
    ListFilter,
    MoreHorizontal,
    Plus,
    Search,
    Workflow,
} from 'lucide-react';
import { useMemo, useState } from 'react';
import { DataTable } from '@/components/data-table/data-table';
import {
    DataTableCard,
    DataTableCardFooter,
} from '@/components/data-table/data-table-card';
import { DataTableColumnHeader } from '@/components/data-table/data-table-column-header';
import { DataTablePagination } from '@/components/data-table/data-table-pagination';
import { DataTableViewOptions } from '@/components/data-table/data-table-view-options';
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
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import {
    HoverCard,
    HoverCardContent,
    HoverCardTrigger,
} from '@/components/ui/hover-card';
import {
    InputGroup,
    InputGroupAddon,
    InputGroupInput,
} from '@/components/ui/input-group';
import { Switch } from '@/components/ui/switch';
import { AutomationSheet } from '@/components/whatsapp/automation-sheet';
import { CategoryTabs } from '@/components/whatsapp/flow/category-tabs';
import type { CategoryChoice } from '@/components/whatsapp/flow/category-tabs';
import {
    categoryIcons,
    FlowPreview,
    FlowSpark,
    StepIconStack,
} from '@/components/whatsapp/flow/flow-drawing';
import { useIsMobile } from '@/hooks/use-mobile';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { formatCount } from '@/lib/whatsapp-campaign';
import {
    categoryLabels,
    flowCategory,
    flowSentence,
    unapprovedTemplate,
} from '@/lib/whatsapp-flow';
import type { FlowCategory, FlowContext } from '@/lib/whatsapp-flow';
import { formatAgo } from '@/lib/whatsapp-usage';
import {
    bulk as bulkAutomations,
    create as createAutomation,
    edit as editAutomation,
    gallery,
    index as automationsIndex,
    toggle as toggleAutomation,
} from '@/routes/whatsapp/automations';
import type {
    Locale,
    WhatsAppAccount,
    WhatsAppAutomation,
    WhatsAppTemplate,
    WhatsAppTriggerOption,
} from '@/types';

type Status = 'active' | 'inactive' | 'attention';

type Row = {
    automation: WhatsAppAutomation;
    name: string;
    sentence: string;
    category: FlowCategory;
    status: Status;
    /** Why it needs attention. */
    problem: string | null;
    trigger: string;
    runs: number;
    success: number | null;
    sent: number;
    readRate: number | null;
    lastRun: string | null;
};

const statuses: Record<Status, { label: string; dot: string; bar: string }> = {
    active: { label: 'Active', dot: 'bg-success', bar: 'bg-primary' },
    inactive: {
        label: 'Inactive',
        dot: 'bg-muted-foreground/50',
        bar: 'bg-muted-foreground/35',
    },
    attention: {
        label: 'Needs attention',
        dot: 'bg-destructive',
        bar: 'bg-destructive',
    },
};

const phoneColumns: VisibilityState = {
    steps: false,
    category: false,
    status: false,
    trigger: false,
    runs: false,
    success: false,
    sent: false,
    readRate: false,
    lastRun: false,
};

const statusKeys = Object.keys(statuses) as Status[];

/**
 * Automations (UC-W4): how many run and which need a look, then every one
 * with the shape of its flow and how its last 30 days went.
 */
export function AutomationsTable({
    automations,
    templates,
    stores,
    agents,
    sources,
    triggers,
    account,
    embedded = false,
}: {
    automations: WhatsAppAutomation[];
    templates: WhatsAppTemplate[];
    stores: { id: number; name: string }[];
    agents: { id: number; name: string }[];
    sources: { value: string; label: string }[];
    triggers: WhatsAppTriggerOption[];
    /** The number they run on. */
    account: WhatsAppAccount;
    /** On the number's own page: a link to all of it, no way to add one. */
    embedded?: boolean;
}) {
    const { t, locale } = useTranslation();
    const isMobile = useIsMobile();
    const [quickForm, setQuickForm] = useState(false);
    const [category, setCategory] = useState<CategoryChoice>('all');
    const [shownStatuses, setShownStatuses] = useState<Status[]>([]);
    const [search, setSearch] = useState('');
    const [selection, setSelection] = useState<Record<string, boolean>>({});
    const [visibility, setVisibility] = useState<VisibilityState>({
        // The sentence under the name already starts with it.
        trigger: false,
        ...(embedded
            ? { category: false, runs: false, success: false }
            : { sent: false, readRate: false, lastRun: false }),
    });
    const [deleting, setDeleting] = useState<number[] | null>(null);

    const rows = useMemo(() => {
        const ctx: FlowContext = {
            triggers,
            templates,
            stores,
            agents,
            sources,
        };

        return automations.map((automation): Row => {
            const problem =
                account.status === 'token_invalid'
                    ? 'Token to replace'
                    : account.status !== 'active'
                      ? 'The number is not active'
                      : automation.flow.nodes.some((node) =>
                              unapprovedTemplate(node, templates),
                          )
                        ? 'A template is not approved'
                        : null;
            const stats = automation.stats;

            return {
                automation,
                name: automation.name,
                sentence: flowSentence(automation.flow, ctx, t),
                category: flowCategory(automation.flow),
                status: !automation.is_active
                    ? 'inactive'
                    : problem
                      ? 'attention'
                      : 'active',
                problem,
                trigger: t(
                    triggers.find((tr) => tr.value === automation.trigger)
                        ?.label ?? automation.trigger,
                ),
                runs: stats?.runs ?? 0,
                success: stats?.finished
                    ? 1 - stats.failed / stats.finished
                    : null,
                sent: stats?.sent ?? 0,
                readRate: stats?.read_rate ?? null,
                lastRun: stats?.last_run_at ?? null,
            };
        });
    }, [
        automations,
        templates,
        stores,
        agents,
        sources,
        triggers,
        account.status,
        t,
    ]);

    const data = useMemo(
        () =>
            rows.filter(
                (row) =>
                    (category === 'all' || row.category === category) &&
                    (shownStatuses.length === 0 ||
                        shownStatuses.includes(row.status)),
            ),
        [rows, category, shownStatuses],
    );

    const labels: Record<string, string> = {
        steps: t('Steps'),
        category: t('Category'),
        status: t('Status'),
        trigger: t('Trigger'),
        runs: t('Runs (30 days)'),
        success: t('Success'),
        sent: t('Messages (30 days)'),
        readRate: t('Read rate'),
        lastRun: t('Last run'),
    };

    const columns = useMemo(
        () => automationColumns(t, locale, (id) => setDeleting([id])),
        [t, locale],
    );

    // eslint-disable-next-line react-hooks/incompatible-library
    const table = useReactTable({
        data,
        columns,
        state: {
            globalFilter: search,
            rowSelection: selection,
            // A phone keeps the name and the switch; the rest is in the flow.
            columnVisibility: isMobile ? phoneColumns : visibility,
        },
        getRowId: (row) => String(row.automation.id),
        onGlobalFilterChange: setSearch,
        onRowSelectionChange: setSelection,
        onColumnVisibilityChange: setVisibility,
        globalFilterFn: (row, _column, value: string) =>
            `${row.original.name} ${row.original.sentence}`
                .toLowerCase()
                .includes(value.trim().toLowerCase()),
        getCoreRowModel: getCoreRowModel(),
        getSortedRowModel: getSortedRowModel(),
        getFilteredRowModel: getFilteredRowModel(),
        getPaginationRowModel: getPaginationRowModel(),
        autoResetPageIndex: false,
        initialState: { pagination: { pageSize: 10 } },
    });

    // Only what is on screen is acted on, never a row a filter hides.
    const selected = table
        .getFilteredSelectedRowModel()
        .rows.map((row) => row.original.automation.id);

    const bulk = (action: 'enable' | 'disable' | 'delete', ids: number[]) =>
        router.post(
            bulkAutomations().url,
            { action, ids },
            { preserveScroll: true, onSuccess: () => setSelection({}) },
        );

    const query = { query: { account: account.id } };
    const browse = (
        <Button asChild variant="outline">
            <Link href={gallery(query)}>
                <LayoutTemplate className="size-4" />
                {t('Ready-made automations')}
            </Link>
        </Button>
    );

    return (
        <section className="space-y-5" aria-labelledby="automations_title">
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="min-w-0 flex-1 basis-72 space-y-1">
                    <h2
                        id="automations_title"
                        className="text-xl font-semibold tracking-tight"
                    >
                        {t('Automations')}
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'What runs on its own for this number. Hover a name to see its steps, click to open it.',
                        )}
                    </p>
                </div>
                {embedded ? (
                    <Button asChild variant="ghost">
                        <Link href={automationsIndex(query)}>
                            {t('View all')}
                            <ArrowRight />
                        </Link>
                    </Button>
                ) : (
                    <div className="flex flex-wrap gap-2">
                        {automations.length > 0 && browse}
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button type="button">
                                    <Plus className="size-4" />
                                    {t('New automation')}
                                    <ChevronDown className="size-4" />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-56">
                                <DropdownMenuItem asChild>
                                    <Link href={createAutomation(query)}>
                                        <Workflow className="size-4" />
                                        {t('Empty canvas')}
                                    </Link>
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    onSelect={() => setQuickForm(true)}
                                >
                                    <ListChecks className="size-4" />
                                    {t('Quick form')}
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                )}
            </div>

            {automations.length === 0 ? (
                <Empty className="border py-14">
                    <EmptyHeader>
                        <EmptyMedia variant="icon">
                            <Workflow />
                        </EmptyMedia>
                        <EmptyTitle>{t('No automation yet')}</EmptyTitle>
                        <EmptyDescription>
                            {t('Start from a ready-made flow and adjust it.')}
                        </EmptyDescription>
                    </EmptyHeader>
                    <EmptyContent>{browse}</EmptyContent>
                </Empty>
            ) : (
                <>
                    {!embedded && <StatusBar rows={rows} />}
                    <DataTableCard className="divide-y-0 bg-muted/50">
                        <div className="flex flex-wrap items-center gap-2 p-3">
                            <InputGroup className="w-full bg-card sm:w-64">
                                <InputGroupAddon>
                                    <Search />
                                </InputGroupAddon>
                                <InputGroupInput
                                    type="search"
                                    value={search}
                                    onChange={(e) => {
                                        setSearch(e.target.value);
                                        table.firstPage();
                                    }}
                                    placeholder={t('Search an automation')}
                                    aria-label={t('Search an automation')}
                                />
                            </InputGroup>
                            <CategoryTabs
                                value={category}
                                categories={rows.map((row) => row.category)}
                                onChange={(next) => {
                                    setCategory(next);
                                    table.firstPage();
                                }}
                            />
                            <div className="ml-auto flex items-center gap-2">
                                <DropdownMenu>
                                    <DropdownMenuTrigger asChild>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            className="h-9 bg-card"
                                        >
                                            <ListFilter className="size-4" />
                                            {t('Status')}
                                            {shownStatuses.length > 0 && (
                                                <span className="tabular-nums">
                                                    {shownStatuses.length}
                                                </span>
                                            )}
                                        </Button>
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent
                                        align="end"
                                        className="w-48"
                                    >
                                        <DropdownMenuLabel>
                                            {t('Filter by status')}
                                        </DropdownMenuLabel>
                                        <DropdownMenuSeparator />
                                        {statusKeys.map((status) => (
                                            <DropdownMenuCheckboxItem
                                                key={status}
                                                checked={shownStatuses.includes(
                                                    status,
                                                )}
                                                onCheckedChange={(on) => {
                                                    setShownStatuses(
                                                        on
                                                            ? [
                                                                  ...shownStatuses,
                                                                  status,
                                                              ]
                                                            : shownStatuses.filter(
                                                                  (s) =>
                                                                      s !==
                                                                      status,
                                                              ),
                                                    );
                                                    table.firstPage();
                                                }}
                                                onSelect={(e) =>
                                                    e.preventDefault()
                                                }
                                            >
                                                {t(statuses[status].label)}
                                            </DropdownMenuCheckboxItem>
                                        ))}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                                {!isMobile && (
                                    <DataTableViewOptions
                                        table={table}
                                        labels={labels}
                                    />
                                )}
                            </div>
                        </div>

                        {selected.length > 0 && (
                            <div className="flex flex-wrap items-center gap-2 px-4 pb-3 text-sm">
                                <span className="mr-2 font-medium tabular-nums">
                                    {t(':count selected', {
                                        count: selected.length,
                                    })}
                                </span>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => bulk('enable', selected)}
                                >
                                    {t('Turn on')}
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => bulk('disable', selected)}
                                >
                                    {t('Turn off')}
                                </Button>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    className="text-destructive hover:text-destructive"
                                    onClick={() => setDeleting(selected)}
                                >
                                    {t('Delete')}
                                </Button>
                            </div>
                        )}

                        <div className="mx-2 mb-2 overflow-hidden rounded-lg border bg-card">
                            <DataTable
                                table={table}
                                columnCount={
                                    table.getVisibleLeafColumns().length
                                }
                                emptyMessage={t('No automation matches')}
                                emptyDescription={t(
                                    'Try another word or category.',
                                )}
                                emptyIcon={<Workflow />}
                            />
                        </div>
                        {table.getPageCount() > 1 && (
                            <DataTableCardFooter className="block border-t-0 bg-transparent px-4">
                                <DataTablePagination table={table} />
                            </DataTableCardFooter>
                        )}
                    </DataTableCard>
                </>
            )}

            <AutomationSheet
                open={quickForm}
                onOpenChange={setQuickForm}
                templates={templates}
                stores={stores}
                // Words and a reply need the canvas.
                triggers={triggers.filter((tr) => tr.category !== 'message')}
                accountId={account.id}
            />

            <AlertDialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {deleting?.length === 1
                                ? t('Delete ":name"?', {
                                      name:
                                          automations.find(
                                              (a) => a.id === deleting[0],
                                          )?.name ?? '',
                                  })
                                : t('Delete these automations?')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {t(
                                'Orders waiting in them are dropped. This cannot be undone.',
                            )}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>{t('Keep')}</AlertDialogCancel>
                        <AlertDialogAction
                            className="bg-destructive text-white hover:bg-destructive/90"
                            onClick={() => {
                                if (deleting) {
                                    bulk('delete', deleting);
                                }

                                setDeleting(null);
                            }}
                        >
                            {t('Delete')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </section>
    );
}

/** One line cut in as many parts as there are automations in each status. */
function StatusBar({ rows }: { rows: Row[] }) {
    const { t } = useTranslation();
    const counts = statusKeys.map((status) => ({
        status,
        count: rows.filter((row) => row.status === status).length,
    }));

    return (
        <div className="space-y-3">
            <div aria-hidden className="flex h-1.5 gap-1">
                {counts
                    .filter(({ count }) => count > 0)
                    .map(({ status, count }) => (
                        <span
                            key={status}
                            style={{ flexGrow: count }}
                            className={cn('rounded-full', statuses[status].bar)}
                        />
                    ))}
            </div>
            <ul className="flex flex-wrap gap-x-6 gap-y-1 text-sm">
                {counts.map(({ status, count }) => (
                    <li key={status} className="flex items-center gap-2">
                        <span
                            aria-hidden
                            className={cn(
                                'size-2 rounded-full',
                                statuses[status].bar,
                            )}
                        />
                        <span className="text-muted-foreground">
                            {t(statuses[status].label)}
                        </span>
                        <span className="font-medium tabular-nums">
                            {count}
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

function automationColumns(
    t: ReturnType<typeof useTranslation>['t'],
    locale: Locale,
    onDelete: (id: number) => void,
): ColumnDef<Row>[] {
    return [
        {
            id: 'select',
            enableHiding: false,
            header: ({ table }) => (
                <Checkbox
                    checked={
                        table.getIsAllPageRowsSelected() ||
                        (table.getIsSomePageRowsSelected() && 'indeterminate')
                    }
                    onCheckedChange={(on) =>
                        table.toggleAllPageRowsSelected(on === true)
                    }
                    aria-label={t('Select all')}
                />
            ),
            cell: ({ row }) => (
                <Checkbox
                    checked={row.getIsSelected()}
                    onCheckedChange={(on) => row.toggleSelected(on === true)}
                    aria-label={t('Select :name', { name: row.original.name })}
                />
            ),
        },
        {
            accessorKey: 'name',
            enableHiding: false,
            header: ({ column }) => (
                <DataTableColumnHeader
                    column={column}
                    title={t('Automation')}
                />
            ),
            cell: ({ row: { original } }) => (
                <div className="flex items-center gap-3">
                    <FlowSpark
                        flow={original.automation.flow}
                        className="w-24 max-lg:hidden"
                    />
                    <div className="w-40 min-w-0 md:w-48 2xl:w-64">
                        <HoverCard openDelay={250} closeDelay={80}>
                            <HoverCardTrigger asChild>
                                <Link
                                    href={editAutomation(
                                        original.automation.id,
                                    )}
                                    className="block truncate font-medium hover:underline"
                                >
                                    {original.name}
                                </Link>
                            </HoverCardTrigger>
                            <HoverCardContent
                                side="right"
                                align="start"
                                className="w-80 space-y-3"
                            >
                                <FlowPreview
                                    flow={original.automation.flow}
                                    className="h-36 rounded-md border"
                                />
                                <div className="flex items-center justify-between gap-3">
                                    <p className="min-w-0 truncate font-medium">
                                        {original.name}
                                    </p>
                                    <StepIconStack
                                        flow={original.automation.flow}
                                    />
                                </div>
                            </HoverCardContent>
                        </HoverCard>
                        <p
                            className="truncate text-xs text-muted-foreground"
                            title={original.sentence}
                        >
                            {original.sentence}
                        </p>
                        {original.status === 'attention' &&
                            original.problem && (
                                <p className="text-xs whitespace-normal text-destructive-text md:hidden">
                                    {t(original.problem)}
                                </p>
                            )}
                    </div>
                </div>
            ),
        },
        {
            id: 'steps',
            accessorFn: (row) => row.automation.flow.nodes.length,
            enableSorting: false,
            header: () => t('Steps'),
            cell: ({ row }) => (
                <StepIconStack flow={row.original.automation.flow} max={3} />
            ),
        },
        {
            accessorKey: 'category',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t('Category')} />
            ),
            cell: ({ row }) => (
                <Badge variant="outline">
                    {t(categoryLabels[row.original.category])}
                </Badge>
            ),
        },
        {
            accessorKey: 'status',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t('Status')} />
            ),
            cell: ({ row: { original } }) => (
                <div className="whitespace-nowrap">
                    <span className="flex items-center gap-2">
                        <span
                            aria-hidden
                            className={cn(
                                'size-2 rounded-full',
                                statuses[original.status].dot,
                            )}
                        />
                        {t(statuses[original.status].label)}
                    </span>
                    {original.status === 'attention' && original.problem && (
                        <span className="block max-w-36 text-xs whitespace-normal text-destructive-text">
                            {t(original.problem)}
                        </span>
                    )}
                </div>
            ),
        },
        {
            accessorKey: 'trigger',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t('Trigger')} />
            ),
            cell: ({ row: { original } }) => {
                const Icon = categoryIcons[original.category];

                return (
                    <span className="flex items-center gap-2 whitespace-nowrap text-muted-foreground">
                        <Icon className="size-4 shrink-0" />
                        <span
                            className="max-w-24 truncate 2xl:max-w-56"
                            title={original.trigger}
                        >
                            {original.trigger}
                        </span>
                    </span>
                );
            },
        },
        {
            accessorKey: 'runs',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t('Runs')} />
            ),
            cell: ({ row }) => (
                <span className="tabular-nums" title={t('Runs (30 days)')}>
                    {formatCount(row.original.runs)}
                </span>
            ),
        },
        {
            accessorKey: 'success',
            sortUndefined: 'last',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t('Success')} />
            ),
            cell: ({ row }) => (
                <RateRing
                    rate={row.original.success}
                    good={0.9}
                    fair={0.7}
                    none={t('No finished run yet')}
                />
            ),
        },
        {
            accessorKey: 'sent',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t('Messages')} />
            ),
            cell: ({ row }) => (
                <span className="tabular-nums" title={t('Messages (30 days)')}>
                    {formatCount(row.original.sent)}
                </span>
            ),
        },
        {
            accessorKey: 'readRate',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t('Read rate')} />
            ),
            cell: ({ row }) => (
                <RateRing
                    rate={row.original.readRate}
                    good={0.7}
                    fair={0.4}
                    none={t('Nothing delivered yet')}
                />
            ),
        },
        {
            accessorKey: 'lastRun',
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t('Last run')} />
            ),
            cell: ({ row: { original } }) => (
                <span className="whitespace-nowrap text-muted-foreground">
                    {original.lastRun
                        ? formatAgo(original.lastRun, locale)
                        : t('Never')}
                </span>
            ),
        },
        {
            id: 'actions',
            enableHiding: false,
            header: () => null,
            cell: ({ row: { original } }) => (
                <div className="flex items-center justify-end gap-1">
                    <Switch
                        checked={original.automation.is_active}
                        onCheckedChange={(on: boolean) =>
                            router.post(
                                toggleAutomation(original.automation.id).url,
                                { is_active: on },
                                { preserveScroll: true },
                            )
                        }
                        aria-label={t('Enable :name', { name: original.name })}
                    />
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                aria-label={t('More actions')}
                            >
                                <MoreHorizontal className="size-4" />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuItem asChild>
                                <Link
                                    href={editAutomation(
                                        original.automation.id,
                                    )}
                                >
                                    {t('Edit')}
                                </Link>
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                variant="destructive"
                                onSelect={() =>
                                    onDelete(original.automation.id)
                                }
                            >
                                {t('Delete')}
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            ),
        },
    ];
}

/** A share as a ring, green from `good`, orange from `fair`. */
function RateRing({
    rate,
    good,
    fair,
    none,
}: {
    rate: number | null;
    good: number;
    fair: number;
    /** Why there is no figure. */
    none: string;
}) {
    if (rate === null) {
        return (
            <span className="text-muted-foreground" title={none}>
                –
            </span>
        );
    }

    const length = 2 * Math.PI * 9;

    return (
        <span className="flex items-center gap-2 tabular-nums">
            <svg
                aria-hidden
                viewBox="0 0 24 24"
                className={cn(
                    'size-6 -rotate-90 fill-none',
                    rate >= good
                        ? 'stroke-success'
                        : rate >= fair
                          ? 'stroke-warning'
                          : 'stroke-destructive',
                )}
                strokeWidth={3}
            >
                <circle cx={12} cy={12} r={9} className="opacity-20" />
                <circle
                    cx={12}
                    cy={12}
                    r={9}
                    strokeLinecap="round"
                    strokeDasharray={`${length * rate} ${length}`}
                />
            </svg>
            {/* Never rounded up to a perfect score. */}
            {Math.floor(rate * 100)} %
        </span>
    );
}
