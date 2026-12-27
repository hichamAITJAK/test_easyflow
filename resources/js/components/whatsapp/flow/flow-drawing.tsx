import { MessageCircle, ShoppingBag, Truck } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { stepIcons } from '@/components/whatsapp/flow/add-step-menu';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import {
    categoryLabels,
    drawFlow,
    flowCategory,
    stepTitle,
} from '@/lib/whatsapp-flow';
import type { FlowCategory, FlowPoint } from '@/lib/whatsapp-flow';
import type { WhatsAppFlow, WhatsAppFlowNode } from '@/types';

export const categoryIcons: Record<FlowCategory, LucideIcon> = {
    order: ShoppingBag,
    shipping: Truck,
    message: MessageCircle,
};

function iconOf(node: WhatsAppFlowNode, flow: WhatsAppFlow): LucideIcon {
    return node.type === 'trigger'
        ? categoryIcons[flowCategory(flow)]
        : stepIcons[node.type === 'action' ? node.data.action : node.type];
}

/** A right-angled line with soft corners. */
function elbow(x1: number, y1: number, x2: number, y2: number, r: number) {
    if (y1 === y2) {
        return `M${x1} ${y1}H${x2}`;
    }

    const middle = (x1 + x2) / 2;
    const down = y2 > y1 ? 1 : -1;

    return `M${x1} ${y1}H${middle - r}Q${middle} ${y1} ${middle} ${y1 + r * down}V${y2 - r * down}Q${middle} ${y2} ${middle + r} ${y2}H${x2}`;
}

const COL = 68;
const ROW = 58;
const TILE = 40;

/** The flow with its icons, on the canvas's dotted ground. */
export function FlowPreview({
    flow,
    className,
}: {
    flow: WhatsAppFlow;
    className?: string;
}) {
    const { points, links, cols, rows } = drawFlow(flow);
    // Short flows keep the size of a four-step one.
    const width = Math.max(cols, 4) * COL + 24;
    const height = Math.max(rows, 2) * ROW + 24;
    const x = (p: FlowPoint) => (width - (cols - 1) * COL) / 2 + p.col * COL;
    const y = (p: FlowPoint) => (height - (rows - 1) * ROW) / 2 + p.row * ROW;

    return (
        <div
            aria-hidden
            className={cn(
                'bg-muted/50 bg-[radial-gradient(color-mix(in_oklab,var(--foreground)_12%,transparent)_1px,transparent_1px)] bg-size-[14px_14px]',
                className,
            )}
        >
            <svg viewBox={`0 0 ${width} ${height}`} className="size-full">
                {links.map(({ from, to }) => (
                    <g key={to.node.id}>
                        <path
                            d={elbow(
                                x(from) + TILE / 2,
                                y(from),
                                x(to) - TILE / 2,
                                y(to),
                                7,
                            )}
                            className="fill-none stroke-foreground/35"
                            strokeWidth={1.25}
                        />
                        <circle
                            cx={x(to) - TILE / 2 - 3}
                            cy={y(to)}
                            r={2}
                            className="fill-foreground/60"
                        />
                    </g>
                ))}
                {points.map((point) => {
                    const { node } = point;
                    const Icon = iconOf(node, flow);
                    const start = node.type === 'trigger';

                    return (
                        <g key={node.id}>
                            <rect
                                x={x(point) - TILE / 2}
                                y={y(point) - TILE / 2}
                                width={TILE}
                                height={TILE}
                                rx={11}
                                strokeWidth={1}
                                className={
                                    start
                                        ? 'fill-primary stroke-primary'
                                        : 'fill-card stroke-border'
                                }
                            />
                            <Icon
                                x={x(point) - 9}
                                y={y(point) - 9}
                                size={18}
                                className={cn(
                                    start
                                        ? 'text-primary-foreground'
                                        : node.type === 'action'
                                          ? 'text-[#0b6b5f] dark:text-[#25D366]'
                                          : 'text-foreground',
                                )}
                            />
                        </g>
                    );
                })}
            </svg>
        </div>
    );
}

/** The flow's shape only: a dot per step, a diamond where it branches. */
export function FlowSpark({
    flow,
    className,
}: {
    flow: WhatsAppFlow;
    className?: string;
}) {
    const { points, links, cols, rows } = drawFlow(flow);
    const width = 124;
    const gap = Math.min(36, (width - 12) / Math.max(cols - 1, 1));
    const x = (p: FlowPoint) => 6 + p.col * gap;
    const y = (p: FlowPoint) => 20 + (p.row - (rows - 1) / 2) * (28 / rows);

    return (
        <svg
            aria-hidden
            viewBox={`0 0 ${width} 40`}
            className={cn('h-10 w-31 shrink-0', className)}
        >
            {links.map(({ from, to }) => (
                <path
                    key={to.node.id}
                    d={elbow(x(from), y(from), x(to), y(to), 2)}
                    className="fill-none stroke-foreground/35"
                />
            ))}
            {points.map((point) =>
                point.node.type === 'condition' ? (
                    <rect
                        key={point.node.id}
                        x={x(point) - 3.25}
                        y={y(point) - 3.25}
                        width={6.5}
                        height={6.5}
                        transform={`rotate(45 ${x(point)} ${y(point)})`}
                        className="fill-card stroke-foreground"
                        strokeWidth={1.25}
                    />
                ) : (
                    <circle
                        key={point.node.id}
                        cx={x(point)}
                        cy={y(point)}
                        r={3.5}
                        strokeWidth={1.25}
                        className={cn(
                            'stroke-foreground',
                            point.node.type === 'trigger'
                                ? 'fill-foreground'
                                : 'fill-card',
                        )}
                    />
                ),
            )}
        </svg>
    );
}

/** What the flow is made of, each kind of step once. */
export function StepIconStack({
    flow,
    max = 4,
}: {
    flow: WhatsAppFlow;
    max?: number;
}) {
    const { t } = useTranslation();
    const kinds = new Map<string, WhatsAppFlowNode>();

    for (const { node } of drawFlow(flow).points) {
        const kind = node.type === 'action' ? node.data.action : node.type;

        if (!kinds.has(kind)) {
            kinds.set(kind, node);
        }
    }

    const nodes = [...kinds.values()];
    const label = nodes
        .map((node) =>
            node.type === 'trigger'
                ? t(categoryLabels[flowCategory(flow)])
                : t(stepTitle(node)),
        )
        .join(', ');

    return (
        <span
            role="img"
            aria-label={label}
            title={label}
            className="inline-flex items-center"
        >
            {nodes.slice(0, max).map((node) => {
                const Icon = iconOf(node, flow);

                return (
                    <span
                        key={node.id}
                        className="-ml-1.5 flex size-7 items-center justify-center rounded-full border-2 border-card bg-muted text-foreground first:ml-0"
                    >
                        <Icon className="size-3.5" />
                    </span>
                );
            })}
            {nodes.length > max && (
                <span className="ml-1 text-xs text-muted-foreground tabular-nums">
                    +{nodes.length - max}
                </span>
            )}
        </span>
    );
}
