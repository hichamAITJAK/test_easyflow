import { confirmationStatusLabels } from '@/lib/order-status';
import type {
    OrderConfirmationStatus,
    WhatsAppAutomationTrigger,
    WhatsAppFlow,
    WhatsAppFlowBranch,
    WhatsAppFlowNode,
    WhatsAppKeywordMatch,
    WhatsAppKeywordTrigger,
    WhatsAppRule,
    WhatsAppRuleField,
    WhatsAppTemplate,
    WhatsAppTriggerOption,
} from '@/types';

/**
 * The automation graph as the canvas edits it. A flow is always a tree:
 * steps are inserted into a branch and removed from it, never wired by
 * hand, so it can be laid out automatically and can never loop.
 */

export type Translate = (
    key: string,
    replacements?: Record<string, string | number>,
) => string;

/** What steps refer to by id, for wording them. */
export type FlowContext = {
    triggers: WhatsAppTriggerOption[];
    templates: WhatsAppTemplate[];
    stores: { id: number; name: string }[];
    agents: { id: number; name: string }[];
    sources: { value: string; label: string }[];
};

export type StepKind =
    | 'condition'
    | 'delay'
    | 'send_template'
    | 'send_text'
    | 'set_status'
    | 'flag_agent'
    | 'assign_agent';

export const stepKindLabels: Record<StepKind, string> = {
    condition: 'Condition',
    delay: 'Wait',
    send_template: 'Send a template',
    send_text: 'Reply',
    set_status: 'Change the order status',
    flag_agent: 'Hand over to an agent',
    assign_agent: 'Assign to an agent',
};

/** What may follow a trigger. Mirrors WhatsAppFlowValidator::fitTrigger. */
export function stepKinds(flow: WhatsAppFlow): StepKind[] {
    return answersMessages(flow)
        ? ['send_text', 'flag_agent', 'assign_agent', 'condition']
        : [
              'send_template',
              'flag_agent',
              'assign_agent',
              'set_status',
              'delay',
              'condition',
          ];
}

export function answersMessages(flow: WhatsAppFlow): boolean {
    return flow.nodes.some(
        (n) => n.type === 'trigger' && n.data.trigger === 'message_received',
    );
}

export const matchLabels: Record<WhatsAppKeywordMatch, string> = {
    contains: 'contains',
    exact: 'is exactly',
    starts: 'starts with',
};

/** Mirrors App\Services\Operations\WhatsApp\WhatsAppReplyText. */
export const replyVariables: Record<string, string> = {
    customer_name: 'Customer name',
    order_reference: 'Order number',
    delivery_status: 'Delivery status',
    product: 'Product',
    total: 'Total',
    store_name: 'Store',
};

export function needsOrder(text: string): boolean {
    return /\{\{\s*(order_reference|delivery_status|product|total)\s*\}\}/.test(
        text,
    );
}

export const settableStatuses = ['confirmed', 'cancelled', 'fake'] as const;

export const ruleFields: Record<
    WhatsAppRuleField,
    { label: string; ops: WhatsAppRule['op'][]; initial: WhatsAppRule['value'] }
> = {
    customer_replied: {
        label: 'Customer replied on WhatsApp',
        ops: ['is'],
        initial: 'no',
    },
    customer_type: { label: 'Customer', ops: ['is'], initial: 'returning' },
    is_blacklisted: {
        label: 'Blacklisted customer',
        ops: ['is'],
        initial: 'no',
    },
    customer_city: { label: 'City', ops: ['in', 'not_in'], initial: [] },
    total_amount: { label: 'Order total', ops: ['gte', 'lte'], initial: '' },
    call_attempts: {
        label: 'Unanswered calls',
        ops: ['gte', 'lte'],
        initial: 3,
    },
    confirmation_status: {
        label: 'Order status',
        ops: ['in', 'not_in'],
        initial: [],
    },
    store_id: { label: 'Store', ops: ['in', 'not_in'], initial: [] },
    source_platform: { label: 'Source', ops: ['in', 'not_in'], initial: [] },
};

export const opLabels: Record<WhatsAppRule['op'], string> = {
    in: 'is one of',
    not_in: 'is not one of',
    gte: 'at least',
    lte: 'at most',
    is: 'is',
};

export const choiceLabels: Record<string, string> = {
    yes: 'Yes',
    no: 'No',
    first_time: 'First order',
    returning: 'Returning customer',
};

export function newId(): string {
    return `n${Math.random().toString(36).slice(2, 10)}`;
}

export function newRule(
    field: WhatsAppRuleField = 'customer_replied',
): WhatsAppRule {
    return {
        field,
        op: ruleFields[field].ops[0],
        value: ruleFields[field].initial,
    };
}

export function newStep(kind: StepKind): WhatsAppFlowNode {
    const id = newId();

    switch (kind) {
        case 'condition':
            return { id, type: 'condition', data: { groups: [[newRule()]] } };
        case 'delay':
            return {
                id,
                type: 'delay',
                data: { mode: 'delay', amount: 2, unit: 'hours' },
            };
        case 'send_template':
            return {
                id,
                type: 'action',
                data: { action: 'send_template', template_id: null },
            };
        case 'send_text':
            return {
                id,
                type: 'action',
                data: { action: 'send_text', text: '', text_without_order: '' },
            };
        case 'set_status':
            return {
                id,
                type: 'action',
                data: { action: 'set_status', status: 'cancelled' },
            };
        case 'assign_agent':
            return {
                id,
                type: 'action',
                data: { action: 'assign_agent', agent_id: null },
            };
        case 'flag_agent':
            return { id, type: 'action', data: { action: 'flag_agent' } };
    }
}

export function newFlow(): WhatsAppFlow {
    return {
        nodes: [
            {
                id: 'trigger',
                type: 'trigger',
                data: { trigger: 'order_created' },
            },
        ],
        edges: [],
    };
}

/** Bring flows saved before the canvas to today's edge shape. */
export function normalizeFlow(flow: WhatsAppFlow): WhatsAppFlow {
    return {
        nodes: flow.nodes,
        edges: flow.edges.map((e) => edge(e.source, e.target, branchOf(e))),
    };
}

function branchOf(e: WhatsAppFlow['edges'][number]): WhatsAppFlowBranch {
    return e.sourceHandle ?? e.label ?? null;
}

function edge(
    source: string,
    target: string,
    sourceHandle: WhatsAppFlowBranch,
) {
    return {
        id: `e-${source}${sourceHandle ? `-${sourceHandle}` : ''}`,
        source,
        target,
        sourceHandle,
    };
}

export function nextId(
    flow: WhatsAppFlow,
    source: string,
    branch: WhatsAppFlowBranch,
): string | null {
    return (
        flow.edges.find((e) => e.source === source && branchOf(e) === branch)
            ?.target ?? null
    );
}

export function branchesOf(node: WhatsAppFlowNode): WhatsAppFlowBranch[] {
    return node.type === 'condition' ? ['true', 'false'] : [null];
}

/**
 * Put a step at the end of `source`'s branch or in the middle of it. What
 * followed continues after the new step, on "yes" when it is a condition.
 */
export function insertStep(
    flow: WhatsAppFlow,
    source: string,
    branch: WhatsAppFlowBranch,
    node: WhatsAppFlowNode,
): WhatsAppFlow {
    const following = nextId(flow, source, branch);
    const edges = flow.edges.filter(
        (e) => !(e.source === source && branchOf(e) === branch),
    );
    edges.push(edge(source, node.id, branch));

    if (following) {
        edges.push(
            edge(node.id, following, node.type === 'condition' ? 'true' : null),
        );
    }

    return { nodes: [...flow.nodes, node], edges };
}

function subtree(flow: WhatsAppFlow, id: string): string[] {
    return [
        id,
        ...flow.edges
            .filter((e) => e.source === id)
            .flatMap((e) => subtree(flow, e.target)),
    ];
}

/**
 * Take a step out and close the gap. Removing a condition keeps its "yes"
 * branch, or its "no" branch when "yes" is empty.
 */
export function removeStep(flow: WhatsAppFlow, id: string): WhatsAppFlow {
    const incoming = flow.edges.find((e) => e.target === id);

    if (!incoming) {
        return flow;
    }

    const kept =
        nextId(flow, id, null) ??
        nextId(flow, id, 'true') ??
        nextId(flow, id, 'false');
    const gone = new Set([id]);

    flow.edges
        .filter((e) => e.source === id && e.target !== kept)
        .forEach((e) => subtree(flow, e.target).forEach((n) => gone.add(n)));

    const edges = flow.edges.filter(
        (e) => !gone.has(e.source) && !gone.has(e.target),
    );

    if (kept) {
        edges.push(edge(incoming.source, kept, branchOf(incoming)));
    }

    return { nodes: flow.nodes.filter((n) => !gone.has(n.id)), edges };
}

export const NODE_WIDTH = 272;
export const NODE_HEIGHT = 84;
const GAP_X = 40;
const GAP_Y = 92;

export type FlowLayout = {
    nodes: { node: WhatsAppFlowNode; x: number; y: number }[];
    /** The open end of each branch, where the next step goes. */
    ends: {
        source: string;
        branch: WhatsAppFlowBranch;
        x: number;
        y: number;
    }[];
};

/** Top to bottom; a condition's two branches side by side, "yes" first. */
export function layoutFlow(flow: WhatsAppFlow): FlowLayout {
    const byId = new Map(flow.nodes.map((n) => [n.id, n]));
    const layout: FlowLayout = { nodes: [], ends: [] };

    // Places what hangs off (source, branch) from `left` on; returns its width.
    const place = (
        source: string,
        branch: WhatsAppFlowBranch,
        left: number,
        depth: number,
    ): number => {
        const node = byId.get(nextId(flow, source, branch) ?? '');

        if (!node) {
            layout.ends.push({
                source,
                branch,
                x: left,
                y: depth * (NODE_HEIGHT + GAP_Y),
            });

            return NODE_WIDTH;
        }

        return placeNode(node, left, depth);
    };

    const placeNode = (
        node: WhatsAppFlowNode,
        left: number,
        depth: number,
    ): number => {
        let width = 0;

        for (const branch of branchesOf(node)) {
            width +=
                (width ? GAP_X : 0) +
                place(
                    node.id,
                    branch,
                    left + (width ? width + GAP_X : 0),
                    depth + 1,
                );
        }

        layout.nodes.push({
            node,
            x: left + (width - NODE_WIDTH) / 2,
            y: depth * (NODE_HEIGHT + GAP_Y),
        });

        return width;
    };

    const trigger = flow.nodes.find((n) => n.type === 'trigger');

    if (trigger) {
        placeNode(trigger, 0, 0);
    }

    return layout;
}

function ruleIsComplete(rule: WhatsAppRule): boolean {
    return Array.isArray(rule.value)
        ? rule.value.length > 0
        : rule.value !== '';
}

/** What still has to be filled in before the flow can be saved. */
export function stepProblem(
    node: WhatsAppFlowNode,
    flow: WhatsAppFlow,
): string | null {
    const kind = node.type === 'action' ? node.data.action : node.type;

    if (kind !== 'trigger' && !stepKinds(flow).includes(kind)) {
        return kind === 'send_text'
            ? 'Only possible when a message starts the flow. Send a template instead.'
            : 'Not possible when a message starts the flow. Remove this step.';
    }

    switch (node.type) {
        case 'trigger':
            return node.data.trigger === 'message_received' &&
                node.data.keywords.length === 0
                ? 'Add at least one word.'
                : null;
        case 'condition':
            return node.data.groups.flat().every(ruleIsComplete)
                ? null
                : 'Complete every condition.';
        case 'delay':
            return node.data.mode === 'at_time'
                ? node.data.time
                    ? null
                    : 'Choose a time.'
                : node.data.amount
                  ? null
                  : 'Choose a wait between 1 minute and 30 days.';
        case 'action':
            if (node.data.action === 'send_template') {
                return node.data.template_id ? null : 'Choose a template.';
            }

            if (node.data.action === 'send_text') {
                return node.data.text.trim() ? null : 'Write the reply.';
            }

            if (node.data.action === 'assign_agent') {
                return node.data.agent_id ? null : 'Choose an agent.';
            }

            return null;
    }
}

/** Saved fine, but would not send yet. */
export function unapprovedTemplate(
    node: WhatsAppFlowNode,
    templates: WhatsAppTemplate[],
): boolean {
    return (
        node.type === 'action' &&
        node.data.action === 'send_template' &&
        node.data.template_id !== null &&
        templates.find(
            (tpl) =>
                node.data &&
                'template_id' in node.data &&
                tpl.id === node.data.template_id,
        )?.status !== 'approved'
    );
}

export function stepTitle(node: WhatsAppFlowNode): string {
    switch (node.type) {
        case 'trigger':
            return 'When';
        case 'condition':
            return 'If';
        case 'delay':
            return 'Wait';
        case 'action':
            return stepKindLabels[node.data.action];
    }
}

/** Yes/no rules read as a statement, so the node's own "Yes" stays clear. */
const isTexts: Record<string, string> = {
    'customer_replied:yes': 'Customer replied on WhatsApp',
    'customer_replied:no': 'Customer did not reply on WhatsApp',
    'customer_type:first_time': 'First order',
    'customer_type:returning': 'Returning customer',
    'is_blacklisted:yes': 'Blacklisted customer',
    'is_blacklisted:no': 'Customer is not blacklisted',
};

function ruleText(rule: WhatsAppRule, ctx: FlowContext, t: Translate): string {
    if (rule.op === 'is') {
        return t(isTexts[`${rule.field}:${rule.value}`] ?? '…');
    }

    const field = t(ruleFields[rule.field].label);

    const names = (Array.isArray(rule.value) ? rule.value : [rule.value]).map(
        (v) => {
            switch (rule.field) {
                case 'store_id':
                    return (
                        ctx.stores.find((s) => s.id === Number(v))?.name ??
                        t('a deleted store')
                    );
                case 'source_platform':
                    return t(
                        ctx.sources.find((s) => s.value === v)?.label ??
                            String(v),
                    );
                case 'confirmation_status':
                    return t(
                        confirmationStatusLabels[v as OrderConfirmationStatus],
                    );
                case 'total_amount':
                    return v === '' ? '…' : `${v} DH`;
                default:
                    return v === '' ? '…' : String(v);
            }
        },
    );

    return `${field} ${t(opLabels[rule.op])} ${names.join(', ') || '…'}`;
}

/** The step in words: what the node shows and the list sentence reuses. */
export function stepText(
    node: WhatsAppFlowNode,
    ctx: FlowContext,
    t: Translate,
): string {
    switch (node.type) {
        case 'trigger':
            if (node.data.trigger === 'message_received') {
                return `${t('Message')} ${t(matchLabels[node.data.match])} ${
                    node.data.keywords.map((word) => `"${word}"`).join(', ') ||
                    '…'
                }`;
            }

            return t(
                ctx.triggers.find((tr) => tr.value === node.data.trigger)
                    ?.label ?? node.data.trigger,
            );

        case 'condition':
            return node.data.groups
                .map((group) =>
                    group
                        .map((rule) => ruleText(rule, ctx, t))
                        .join(` ${t('and')} `),
                )
                .join(` ${t('or')} `);

        case 'delay':
            if (node.data.mode === 'at_time') {
                return t('until :time', { time: node.data.time || '…' });
            }

            return `${node.data.amount || '…'} ${t(
                Number(node.data.amount) === 1
                    ? node.data.unit.slice(0, -1)
                    : node.data.unit,
            )}`;

        case 'action': {
            const { data } = node;

            switch (data.action) {
                case 'send_template':
                    return data.template_id
                        ? (ctx.templates.find(
                              (tpl) => tpl.id === data.template_id,
                          )?.name ?? t('a deleted template'))
                        : t('No template chosen');
                case 'send_text':
                    return data.text.trim() || t('No text yet');
                case 'set_status':
                    return t(confirmationStatusLabels[data.status]);
                case 'flag_agent':
                    return t('Moves to the top of the queue');
                case 'assign_agent':
                    return data.agent_id
                        ? (ctx.agents.find((a) => a.id === data.agent_id)
                              ?.name ?? t('a former agent'))
                        : t('No agent chosen');
            }
        }
    }
}

/** The whole flow as one sentence, for the automations list. */
export function flowSentence(
    flow: WhatsAppFlow,
    ctx: FlowContext,
    t: Translate,
): string {
    const parts: string[] = [];
    let node: WhatsAppFlowNode | undefined = flow.nodes.find(
        (n) => n.type === 'trigger',
    );
    let otherBranch = false;
    // Replies can be long; the list only needs to say which one it is.
    const short = (words: string) =>
        words.length > 60 ? `${words.slice(0, 60).trimEnd()}…` : words;

    while (node) {
        const current: WhatsAppFlowNode = node;
        const words =
            current.type === 'action' && current.data.action === 'send_text'
                ? short(stepText(current, ctx, t))
                : stepText(current, ctx, t);
        const text =
            current.type === 'condition'
                ? words.charAt(0).toLowerCase() + words.slice(1)
                : words;

        parts.push(
            current.type === 'action' && current.data.action === 'flag_agent'
                ? t('Hand over to an agent').toLowerCase()
                : current.type === 'trigger'
                  ? text
                  : `${t(stepTitle(current)).toLowerCase()} ${text}`,
        );

        const yes = nextId(
            flow,
            current.id,
            current.type === 'condition' ? 'true' : null,
        );
        const no = nextId(flow, current.id, 'false');
        otherBranch ||= Boolean(yes && no);
        node = flow.nodes.find((n) => n.id === (yes ?? no));
    }

    return (
        parts.join(' → ') + (otherBranch ? ` (${t('and another branch')})` : '')
    );
}

export type FlowPoint = { node: WhatsAppFlowNode; col: number; row: number };

/** Left to right, for the small drawings: a column per step, a row per branch. */
export function drawFlow(flow: WhatsAppFlow): {
    points: FlowPoint[];
    links: { from: FlowPoint; to: FlowPoint }[];
    cols: number;
    rows: number;
} {
    const byId = new Map(flow.nodes.map((n) => [n.id, n]));
    const points: FlowPoint[] = [];
    const links: { from: FlowPoint; to: FlowPoint }[] = [];
    let rows = 0;

    const place = (node: WhatsAppFlowNode, col: number): FlowPoint => {
        const point: FlowPoint = { node, col, row: 0 };
        points.push(point);

        const children = branchesOf(node)
            .map((branch) => byId.get(nextId(flow, node.id, branch) ?? ''))
            .filter((child) => child !== undefined)
            .map((child) => place(child, col + 1));

        point.row = children.length
            ? (children[0].row + children[children.length - 1].row) / 2
            : rows++;
        children.forEach((to) => links.push({ from: point, to }));

        return point;
    };

    const trigger = flow.nodes.find((n) => n.type === 'trigger');

    if (trigger) {
        place(trigger, 0);
    }

    return {
        points,
        links,
        cols: Math.max(1, ...points.map((p) => p.col + 1)),
        rows: Math.max(1, rows),
    };
}

export type FlowCategory = WhatsAppTriggerOption['category'];

export const categoryLabels: Record<FlowCategory, string> = {
    order: 'Order',
    shipping: 'Shipping',
    message: 'Message',
};

/** Mirrors App\Enums\WhatsAppAutomationTrigger::category. */
export function flowCategory(flow: WhatsAppFlow): FlowCategory {
    const trigger = flow.nodes.find((n) => n.type === 'trigger');

    switch (trigger?.type === 'trigger' && trigger.data.trigger) {
        case 'message_received':
            return 'message';
        case 'shipment_created':
        case 'out_for_delivery':
        case 'delivered':
        case 'returned':
            return 'shipping';
        default:
            return 'order';
    }
}

/** What stands between a ready-made flow and its first message. */
export function recipeState(
    flow: WhatsAppFlow,
    templates: WhatsAppTemplate[],
): 'ready' | 'unapproved' | 'incomplete' {
    if (flow.nodes.some((node) => stepProblem(node, flow))) {
        return 'incomplete';
    }

    return flow.nodes.some((node) => unapprovedTemplate(node, templates))
        ? 'unapproved'
        : 'ready';
}

export type Recipe = {
    key: string;
    name: string;
    description: string;
    build: (templates: WhatsAppTemplate[]) => WhatsAppFlow;
};

/** Trigger, then each step after the previous one ("yes" of a condition). */
function chain(
    trigger:
        | Exclude<WhatsAppAutomationTrigger, 'message_received'>
        | WhatsAppKeywordTrigger,
    steps: WhatsAppFlowNode[],
): WhatsAppFlow {
    const start = newFlow();
    start.nodes = [
        {
            id: 'trigger',
            type: 'trigger',
            data: typeof trigger === 'string' ? { trigger } : trigger,
        },
    ];

    let previous: WhatsAppFlowNode = start.nodes[0];

    return steps.reduce((flow, built, i) => {
        // Not random: the server renders this same flow.
        const step = { ...built, id: `step-${i + 1}` };
        const next = insertStep(
            flow,
            previous.id,
            previous.type === 'condition' ? 'true' : null,
            step,
        );
        previous = step;

        return next;
    }, start);
}

function send(templates: WhatsAppTemplate[], name: string): WhatsAppFlowNode {
    const matches = templates.filter((tpl) => tpl.name === name);
    const best = matches.find((tpl) => tpl.status === 'approved') ?? matches[0];

    return {
        id: newId(),
        type: 'action',
        data: { action: 'send_template', template_id: best?.id ?? null },
    };
}

const wait = (
    amount: number,
    unit: 'minutes' | 'hours' | 'days',
): WhatsAppFlowNode => ({
    id: newId(),
    type: 'delay',
    data: { mode: 'delay', amount, unit },
});

const when = (rule: WhatsAppRule): WhatsAppFlowNode => ({
    id: newId(),
    type: 'condition',
    data: { groups: [[rule]] },
});

const noReply = () =>
    when({ field: 'customer_replied', op: 'is', value: 'no' });

const wrote = (keywords: string[]): WhatsAppKeywordTrigger => ({
    trigger: 'message_received',
    match: 'contains',
    keywords,
});

const reply = (text: string, withoutOrder = ''): WhatsAppFlowNode => ({
    id: newId(),
    type: 'action',
    data: { action: 'send_text', text, text_without_order: withoutOrder },
});

export const recipes: Recipe[] = [
    {
        key: 'where-is-order',
        name: 'Answer "where is my order?"',
        description:
            'When a customer asks, reply with the delivery status of their order.',
        build: () =>
            chain(
                wrote([
                    'où est ma commande',
                    'où en est ma commande',
                    'fin wslat',
                    'suivi',
                    'فين وصلات',
                    'فين الطلبية',
                ]),
                [
                    reply(
                        'Bonjour {{customer_name}}, votre commande {{order_reference}} : {{delivery_status}}.',
                        'Bonjour, nous ne trouvons pas de commande avec ce numéro. Avec quel numéro avez-vous commandé ?',
                    ),
                ],
            ),
    },
    {
        key: 'price',
        name: 'Answer price questions',
        description: 'You write the reply; the usual words are ready.',
        build: () =>
            chain(
                wrote([
                    'prix',
                    'combien',
                    'ch7al',
                    'chhal',
                    'taman',
                    'بشحال',
                    'ثمن',
                ]),
                [reply('')],
            ),
    },
    {
        key: 'reminder',
        name: 'Remind customers who did not reply',
        description:
            'Ask again after 3 hours if the order is still open and nobody replied.',
        build: (templates) =>
            chain('order_created', [
                wait(3, 'hours'),
                noReply(),
                send(templates, 'order_confirmation'),
            ]),
    },
    {
        key: 'handover',
        name: 'Hand silent orders to an agent',
        description:
            'After 2 hours without a reply, the order moves to the top of the queue.',
        build: () =>
            chain('order_created', [
                wait(2, 'hours'),
                noReply(),
                newStep('flag_agent'),
            ]),
    },
    {
        key: 'missed-calls',
        name: 'Write after 3 unanswered calls',
        description:
            'When calling does not work, let the customer confirm on WhatsApp.',
        build: (templates) =>
            chain('no_answer', [
                when({ field: 'call_attempts', op: 'gte', value: 3 }),
                send(templates, 'order_confirmation'),
            ]),
    },
    {
        key: 'evening',
        name: 'Write in the evening after a missed call',
        description:
            'Some customers only answer after work: send the confirmation at 19:00 if they have not replied.',
        build: (templates) =>
            chain('no_answer', [
                {
                    id: newId(),
                    type: 'delay',
                    data: { mode: 'at_time', time: '19:00' },
                },
                noReply(),
                send(templates, 'order_confirmation'),
            ]),
    },
    {
        key: 'big-order',
        name: 'Call big orders first',
        description:
            'Orders of 1000 DH or more go to the top of the queue. Change the amount to suit you.',
        build: () =>
            chain('order_created', [
                when({ field: 'total_amount', op: 'gte', value: 1000 }),
                newStep('flag_agent'),
            ]),
    },
    {
        key: 'blacklisted',
        name: 'Check blacklisted customers',
        description:
            'An order from a blacklisted customer goes to an agent before anything else.',
        build: () =>
            chain('order_created', [
                when({ field: 'is_blacklisted', op: 'is', value: 'yes' }),
                newStep('flag_agent'),
            ]),
    },
    {
        key: 'change-request',
        name: 'Hand change requests to an agent',
        description:
            'A customer who wants to change the address or the size gets a reply, and an agent calls.',
        build: () =>
            chain(
                wrote([
                    'changer',
                    'modifier',
                    'bghit nbdel',
                    'nbdel',
                    'بغيت نبدل',
                    'تغيير',
                ]),
                [
                    when({
                        field: 'confirmation_status',
                        op: 'in',
                        value: [
                            'new',
                            'assigned',
                            'callback',
                            'voicemail',
                            'no_answer',
                            'busy',
                            'whatsapp_sent',
                        ],
                    }),
                    newStep('flag_agent'),
                    reply(
                        'Bien reçu {{customer_name}}. Un conseiller vous appellera pour modifier votre commande.',
                    ),
                ],
            ),
    },
    {
        key: 'out-for-delivery',
        name: 'Announce the delivery',
        description:
            'Tell the customer the parcel is on its way today: fewer missed deliveries.',
        build: (templates) =>
            chain('out_for_delivery', [send(templates, 'out_for_delivery')]),
    },
    {
        key: 'thank-you',
        name: 'Say thank you the next morning',
        description: 'After the delivery, wait until 10:00 and thank them.',
        build: (templates) =>
            chain('delivered', [
                {
                    id: newId(),
                    type: 'delay',
                    data: { mode: 'at_time', time: '10:00' },
                },
                send(templates, 'thank_you_delivered'),
            ]),
    },
];
