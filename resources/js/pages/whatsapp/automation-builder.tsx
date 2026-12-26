import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Undo2 } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { FlowCanvas } from '@/components/whatsapp/flow/flow-canvas';
import { RunsSheet } from '@/components/whatsapp/flow/runs-sheet';
import { StepSheet } from '@/components/whatsapp/flow/step-sheet';
import { useTranslation } from '@/hooks/use-translation';
import {
    insertStep,
    newFlow,
    newStep,
    normalizeFlow,
    recipes,
    removeStep,
    stepProblem,
} from '@/lib/whatsapp-flow';
import type { FlowContext } from '@/lib/whatsapp-flow';
import { index as automationsIndex } from '@/routes/whatsapp/automations';
import {
    store as storeFlow,
    update as updateFlow,
} from '@/routes/whatsapp/automations/flow';
import type {
    WhatsAppAccount,
    WhatsAppAutomation,
    WhatsAppAutomationRun,
    WhatsAppFlow,
    WhatsAppTemplate,
    WhatsAppTriggerOption,
} from '@/types';

type Props = {
    account: WhatsAppAccount;
    automation: WhatsAppAutomation | null;
    templates: WhatsAppTemplate[];
    sample: Record<string, string>;
    stores: { id: number; name: string }[];
    agents: { id: number; name: string }[];
    sources: { value: string; label: string }[];
    triggers: WhatsAppTriggerOption[];
    runs: WhatsAppAutomationRun[];
};

/**
 * The visual automation builder (PRD 13.6, UC-W4). Nothing is saved until
 * Save; every change to the flow can be undone.
 */
export default function AutomationBuilder({
    account,
    automation,
    templates,
    sample,
    stores,
    agents,
    sources,
    triggers,
    runs,
}: Props) {
    const { t } = useTranslation();

    const [initial] = useState(() => {
        if (automation) {
            return {
                name: automation.name,
                active: automation.is_active,
                flow: normalizeFlow(automation.flow),
            };
        }

        const key = new URLSearchParams(
            typeof window === 'undefined' ? '' : window.location.search,
        ).get('recipe');
        const recipe = recipes.find((r) => r.key === key);

        return {
            name: recipe ? t(recipe.name) : '',
            active: true,
            flow: recipe ? recipe.build(templates) : newFlow(),
        };
    });

    const [name, setName] = useState(initial.name);
    const [active, setActive] = useState(initial.active);
    const [flow, setFlow] = useState<WhatsAppFlow>(initial.flow);
    const [history, setHistory] = useState<WhatsAppFlow[]>([]);
    const [savedAs, setSavedAs] = useState(() => JSON.stringify(initial));
    const [selected, setSelected] = useState<{
        id: string;
        before: WhatsAppFlow;
    } | null>(null);
    const [checked, setChecked] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);

    const snapshot = JSON.stringify({ name, active, flow });
    const dirty = snapshot !== savedAs;

    const ctx: FlowContext = useMemo(
        () => ({ triggers, templates, stores, agents, sources }),
        [triggers, templates, stores, agents, sources],
    );

    // What is missing shows once a save was tried; it clears as it is fixed.
    const problems = useMemo(() => {
        const found: Record<string, string> = {};

        for (const node of flow.nodes) {
            const problem = stepProblem(node);

            if (problem && checked) {
                found[node.id] = t(problem);
            } else if (errors[`nodes.${node.id}`]) {
                found[node.id] = errors[`nodes.${node.id}`];
            }
        }

        return found;
    }, [flow, checked, errors, t]);

    const commit = (next: WhatsAppFlow, before: WhatsAppFlow = flow) => {
        if (next !== before) {
            setHistory((past) => [...past.slice(-49), before]);
            setFlow(next);
        }
    };

    const undo = () => {
        const previous = history.at(-1);

        if (previous) {
            setFlow(previous);
            setHistory(history.slice(0, -1));
        }
    };

    // Edits in the drawer count as one change to undo, made on closing it.
    const closeStep = () => {
        if (selected) {
            commit(flow, selected.before);
        }

        setSelected(null);
    };

    useEffect(() => {
        if (!dirty) {
            return;
        }

        const message = t('Leave without saving your changes?');
        const off = router.on('before', (event) => {
            const { visit } = event.detail;

            if (
                visit.method === 'get' &&
                visit.url.pathname !== window.location.pathname
            ) {
                return window.confirm(message);
            }
        });
        const onUnload = (event: BeforeUnloadEvent) => event.preventDefault();
        window.addEventListener('beforeunload', onUnload);

        return () => {
            off();
            window.removeEventListener('beforeunload', onUnload);
        };
    }, [dirty, t]);

    const save = () => {
        setChecked(true);
        setErrors({});

        if (!name.trim()) {
            setErrors({ name: t('Give this automation a name.') });
            document.getElementById('automation_name')?.focus();

            return;
        }

        if (flow.nodes.some((node) => stepProblem(node))) {
            toast.error(t('Some steps are not complete.'), {
                position: 'top-center',
            });

            return;
        }

        const payload = { name: name.trim(), is_active: active, flow };
        const options = {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setProcessing(true),
            onSuccess: () => {
                setSavedAs(snapshot);
                setChecked(false);
            },
            onError: (e: Record<string, string>) => {
                setErrors(e);
                toast.error(e.flow ?? t('Some steps are not complete.'), {
                    position: 'top-center',
                });
            },
            onFinish: () => setProcessing(false),
        };

        if (automation) {
            router.put(updateFlow(automation.id).url, payload, options);
        } else {
            router.post(
                storeFlow().url,
                { ...payload, whatsapp_account_id: account.id },
                options,
            );
        }
    };

    const step = flow.nodes.find((node) => node.id === selected?.id) ?? null;

    return (
        <div className="flex h-[calc(100svh-3rem)] min-h-[32rem] flex-col">
            <Head title={name || t('New automation')} />
            <h1 className="sr-only">{name || t('New automation')}</h1>

            <header className="flex flex-wrap items-center gap-x-3 gap-y-2 border-b px-4 py-3">
                <Button
                    asChild
                    variant="ghost"
                    size="icon"
                    aria-label={t('Back to automations')}
                >
                    <Link
                        href={automationsIndex({
                            query: { account: account.id },
                        })}
                    >
                        <ArrowLeft className="size-4" />
                    </Link>
                </Button>
                <div className="min-w-48 flex-1 sm:max-w-sm">
                    <Input
                        id="automation_name"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        placeholder={t('Name this automation')}
                        aria-label={t('Name')}
                        aria-invalid={Boolean(errors.name)}
                        aria-describedby={
                            errors.name ? 'automation_name_error' : undefined
                        }
                        maxLength={120}
                    />
                    {errors.name && (
                        <p
                            id="automation_name_error"
                            className="mt-1 text-xs text-destructive"
                        >
                            {errors.name}
                        </p>
                    )}
                </div>
                <span className="text-sm text-muted-foreground tabular-nums max-lg:hidden">
                    {account.display_phone_number}
                </span>
                <div className="ml-auto flex items-center gap-2">
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={undo}
                        disabled={history.length === 0}
                    >
                        <Undo2 className="size-4" />
                        <span className="max-sm:sr-only">{t('Undo')}</span>
                    </Button>
                    {automation && (
                        <RunsSheet runs={runs} triggers={triggers} />
                    )}
                    <div className="flex items-center gap-2 px-2">
                        <Switch
                            id="automation_active"
                            checked={active}
                            onCheckedChange={(on: boolean) => setActive(on)}
                        />
                        <Label htmlFor="automation_active">
                            {active ? t('On') : t('Off')}
                        </Label>
                    </div>
                    <Button
                        type="button"
                        onClick={save}
                        disabled={processing || (!dirty && automation !== null)}
                    >
                        {processing && <Spinner className="size-4" />}
                        {t('Save')}
                    </Button>
                </div>
            </header>

            <div className="min-h-0 flex-1 bg-muted/30">
                <FlowCanvas
                    flow={flow}
                    ctx={ctx}
                    selectedId={selected?.id ?? null}
                    problems={problems}
                    onSelect={(id) => setSelected({ id, before: flow })}
                    onInsert={(source, branch, kind) => {
                        const added = newStep(kind);
                        const next = insertStep(flow, source, branch, added);
                        commit(next);

                        // Nothing to choose for a handover.
                        if (kind !== 'flag_agent') {
                            setSelected({ id: added.id, before: next });
                        }
                    }}
                />
            </div>

            <StepSheet
                step={step}
                ctx={ctx}
                sample={sample}
                problem={step ? problems[step.id] : undefined}
                onChange={(next) => {
                    setFlow({
                        ...flow,
                        nodes: flow.nodes.map((n) =>
                            n.id === next.id ? next : n,
                        ),
                    });
                    setErrors({});
                }}
                onClose={closeStep}
                onDelete={() => {
                    if (selected) {
                        commit(
                            removeStep(selected.before, selected.id),
                            selected.before,
                        );
                    }

                    setSelected(null);
                }}
            />
        </div>
    );
}
