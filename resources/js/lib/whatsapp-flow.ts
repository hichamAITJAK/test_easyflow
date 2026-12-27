import { confirmationStatusLabels } from '@/lib/order-status';
import type {
    OrderConfirmationStatus,
    WhatsAppFlow,
    WhatsAppFlowBranch,
    WhatsAppFlowNode,
    WhatsAppKeywordMatch,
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
    | 'assign_agent'
    | 'send_buttons'
    | 'cancel_reasons'
    | 'flag_edit'
    | 'require_call'
    | 'alert_team'
    | 'tag_order'
    | 'stop_bot';

export const stepKindLabels: Record<StepKind, string> = {
    condition: 'Condition',
    delay: 'Wait',
    send_template: 'Send a template',
    send_text: 'Reply',
    set_status: 'Change the order status',
    flag_agent: 'Hand over to an agent',
    assign_agent: 'Assign to an agent',
    send_buttons: 'Reply with buttons',
    cancel_reasons: 'Ask why they cancel',
    flag_edit: 'Mark "Edit requested"',
    require_call: 'Require a call',
    alert_team: 'Alert the team',
    tag_order: 'Label the order',
    stop_bot: 'Stop the bot in this chat',
};

/** What may follow a trigger. Mirrors WhatsAppFlowValidator::fitTrigger. */
export function stepKinds(flow: WhatsAppFlow): StepKind[] {
    return answersMessages(flow)
        ? [
              'send_text',
              'send_buttons',
              'cancel_reasons',
              'flag_agent',
              'flag_edit',
              'alert_team',
              'stop_bot',
              'assign_agent',
              'tag_order',
              'condition',
          ]
        : [
              'send_template',
              'flag_agent',
              'require_call',
              'alert_team',
              'assign_agent',
              'tag_order',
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
    media: 'is a photo, a voice note or a file',
    location: 'is a location',
    first: 'is the first one, with no open order',
    closed: 'comes during quiet hours',
    any: 'is anything else',
};

/** Matches that need words. Mirrors WhatsAppKeywordMatcher::KINDS. */
export function matchesWords(match: WhatsAppKeywordMatch): boolean {
    return ['contains', 'exact', 'starts'].includes(match);
}

/** What a button does. Mirrors WhatsAppButtonActions::PAYLOADS. */
export const buttonActions: Record<string, string> = {
    confirm: 'Confirms the order',
    edit: 'Asks for a change',
    cancel: 'Cancels the order',
    call_later: 'Asks to be called later',
    available: 'Is available for the delivery',
    postpone: 'Postpones the delivery',
    tomorrow: 'Delivery tomorrow',
    other_day: 'Delivery another day',
    delivery_cancel: 'No longer wants the parcel',
    refusal_product: 'Refused because of the product',
    refusal_price: 'Refused because of the price',
    refusal_delay: 'Refused because of the delay',
    problem: 'Reports a problem',
    rate_good: 'Is satisfied',
    rate_bad: 'Is not satisfied',
    products: 'Opens the shop',
    track: 'Tracks the order',
    agent: 'Asks for a person',
};

/** Mirrors App\Services\Operations\WhatsApp\WhatsAppReplyText. */
export const replyVariables: Record<string, string> = {
    customer_name: 'Customer name',
    order_reference: 'Order number',
    delivery_status: 'Delivery status',
    product: 'Product',
    total: 'Total',
    store_name: 'Store',
    tracking: 'Tracking number',
    shop_link: 'Shop link',
    opening_time: 'Opening time',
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
    address_complete: {
        label: 'Complete address',
        ops: ['is'],
        initial: 'no',
    },
    delivered_orders: {
        label: 'Parcels already received',
        ops: ['gte', 'lte'],
        initial: 1,
    },
    refused_orders: {
        label: 'Parcels already refused',
        ops: ['gte', 'lte'],
        initial: 1,
    },
    days_without_update: {
        label: 'Days without news of the parcel',
        ops: ['gte', 'lte'],
        initial: 3,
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
        case 'send_buttons':
            return {
                id,
                type: 'action',
                data: {
                    action: 'send_buttons',
                    text: '',
                    text_without_order: '',
                    buttons: [{ text: '', payload: 'agent' }],
                },
            };
        case 'require_call':
            return {
                id,
                type: 'action',
                data: { action: 'require_call', mode: 'confirm' },
            };
        case 'tag_order':
            return {
                id,
                type: 'action',
                data: { action: 'tag_order', tag: '' },
            };
        default:
            return { id, type: 'action', data: { action: kind } };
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
        return !answersMessages(flow) &&
            (kind === 'send_text' || kind === 'send_buttons')
            ? 'Only possible when a message starts the flow. Send a template instead.'
            : !answersMessages(flow)
              ? 'Only possible when a message starts the flow. Remove this step.'
              : 'Not possible when a message starts the flow. Remove this step.';
    }

    switch (node.type) {
        case 'trigger':
            return node.data.trigger === 'message_received' &&
                matchesWords(node.data.match) &&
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

            if (node.data.action === 'send_buttons') {
                const { text, buttons } = node.data;

                if (!text.trim()) {
                    return 'Write the reply.';
                }

                return buttons.length > 0 &&
                    buttons.every((b) => b.text.trim()) &&
                    new Set(buttons.map((b) => b.text.trim())).size ===
                        buttons.length &&
                    new Set(buttons.map((b) => b.payload)).size ===
                        buttons.length
                    ? null
                    : 'Add 1 to 3 buttons, each with its own text and action.';
            }

            if (node.data.action === 'tag_order') {
                return node.data.tag.trim() ? null : 'Write a label.';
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
    'address_complete:yes': 'The address is complete',
    'address_complete:no': 'The address is incomplete',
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
                if (!matchesWords(node.data.match)) {
                    return `${t('Message')} ${t(matchLabels[node.data.match])}`;
                }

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
                case 'send_buttons':
                    return data.text.trim()
                        ? `${data.text.trim()} [${data.buttons.map((b) => b.text).join(' | ')}]`
                        : t('No text yet');
                case 'require_call':
                    return data.mode === 'first'
                        ? t('Before any confirmation request')
                        : t('Even after a tap on Confirm');
                case 'tag_order':
                    return data.tag ? t(data.tag) : '…';
                case 'alert_team':
                    return t('Shown in Requests');
                case 'stop_bot':
                    return t('Until an agent marks it as done');
                case 'cancel_reasons':
                    return t('With a list of reasons');
                case 'flag_edit':
                    return t('Moves to the top of the queue');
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
            current.type === 'action' &&
            (current.data.action === 'send_text' ||
                current.data.action === 'send_buttons')
                ? short(stepText(current, ctx, t))
                : stepText(current, ctx, t);
        const text =
            current.type === 'condition'
                ? words.charAt(0).toLowerCase() + words.slice(1)
                : words;

        parts.push(
            current.type === 'action' &&
                [
                    'flag_agent',
                    'flag_edit',
                    'alert_team',
                    'stop_bot',
                    'cancel_reasons',
                ].includes(current.data.action)
                ? t(stepTitle(current)).toLowerCase()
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
        case 'delivery_failed':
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
