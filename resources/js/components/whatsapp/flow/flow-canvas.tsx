import '@xyflow/react/dist/base.css';
import {
    Background,
    BaseEdge,
    Controls,
    EdgeLabelRenderer,
    getSmoothStepPath,
    Handle,
    Position,
    ReactFlow,
} from '@xyflow/react';
import type { Edge, EdgeProps, Node, NodeProps } from '@xyflow/react';
import { Plus, TriangleAlert, Zap } from 'lucide-react';
import { createContext, useContext, useMemo } from 'react';
import {
    AddStepMenu,
    stepIcons,
} from '@/components/whatsapp/flow/add-step-menu';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import {
    layoutFlow,
    NODE_HEIGHT,
    NODE_WIDTH,
    stepKinds,
    stepText,
    stepTitle,
    unapprovedTemplate,
} from '@/lib/whatsapp-flow';
import type { FlowContext, StepKind } from '@/lib/whatsapp-flow';
import type {
    WhatsAppFlow,
    WhatsAppFlowBranch,
    WhatsAppFlowNode,
} from '@/types';

type CanvasActions = {
    ctx: FlowContext;
    selectedId: string | null;
    problems: Record<string, string>;
    onSelect: (id: string) => void;
    onInsert: (
        source: string,
        branch: WhatsAppFlowBranch,
        kind: StepKind,
    ) => void;
};

const CanvasContext = createContext<
    (CanvasActions & { allowed: StepKind[] }) | null
>(null);

function useCanvas(): CanvasActions & { allowed: StepKind[] } {
    const value = useContext(CanvasContext);

    if (!value) {
        throw new Error('Flow nodes render inside FlowCanvas.');
    }

    return value;
}

type StepNodeType = Node<{ step: WhatsAppFlowNode }, 'step'>;
type EndNodeType = Node<
    { source: string; branch: WhatsAppFlowBranch; first: boolean },
    'end'
>;
type FlowEdgeType = Edge<
    { branch: WhatsAppFlowBranch; insertable: boolean },
    'flow'
>;

const hiddenHandle = '!size-0 !min-h-0 !min-w-0 !border-0 !bg-transparent';

/** One step: what it is, what it says, and what is wrong with it. */
function StepNode({ data: { step } }: NodeProps<StepNodeType>) {
    const { t } = useTranslation();
    const { ctx, selectedId, problems, onSelect } = useCanvas();
    const problem = problems[step.id];
    const warning = unapprovedTemplate(step, ctx.templates);
    const Icon =
        step.type === 'trigger'
            ? Zap
            : stepIcons[step.type === 'action' ? step.data.action : step.type];

    return (
        <>
            <Handle
                type="target"
                position={Position.Top}
                className={hiddenHandle}
                isConnectable={false}
            />
            <button
                type="button"
                onClick={() => onSelect(step.id)}
                style={{ width: NODE_WIDTH, height: NODE_HEIGHT }}
                className={cn(
                    'nopan pointer-events-auto flex cursor-pointer items-center gap-3 rounded-xl border bg-card px-3.5 text-left text-card-foreground shadow-xs transition-[border-color,box-shadow] duration-150 outline-none hover:border-foreground/30 hover:shadow-md focus-visible:ring-3 focus-visible:ring-ring/50',
                    selectedId === step.id &&
                        'border-primary ring-3 ring-ring/30',
                    problem && 'border-destructive',
                )}
            >
                <span
                    className={cn(
                        'flex size-9 shrink-0 items-center justify-center rounded-lg',
                        step.type === 'trigger' &&
                            'bg-primary text-primary-foreground',
                        step.type === 'action' &&
                            'bg-[#25D366]/15 text-[#0b6b5f] dark:text-[#25D366]',
                        (step.type === 'delay' || step.type === 'condition') &&
                            'bg-muted text-foreground',
                    )}
                >
                    <Icon className="size-4" />
                </span>
                <span className="min-w-0 flex-1">
                    <span className="block text-xs text-muted-foreground">
                        {t(stepTitle(step))}
                    </span>
                    <span className="line-clamp-2 text-sm leading-snug font-medium break-words">
                        {stepText(step, ctx, t)}
                    </span>
                    {(problem || warning) && (
                        <span
                            className={cn(
                                'mt-0.5 flex items-center gap-1 truncate text-xs',
                                problem
                                    ? 'text-destructive'
                                    : 'text-amber-700 dark:text-amber-400',
                            )}
                        >
                            <TriangleAlert className="size-3 shrink-0" />
                            <span className="truncate">
                                {problem ?? t('Not approved by Meta yet')}
                            </span>
                        </span>
                    )}
                </span>
            </button>
            <Handle
                type="source"
                position={Position.Bottom}
                className={hiddenHandle}
                isConnectable={false}
            />
        </>
    );
}

/** The open end of a branch. */
function EndNode({ data }: NodeProps<EndNodeType>) {
    const { t } = useTranslation();
    const { allowed, onInsert } = useCanvas();

    return (
        <div style={{ width: NODE_WIDTH }} className="flex justify-center">
            <Handle
                type="target"
                position={Position.Top}
                className={hiddenHandle}
                isConnectable={false}
            />
            <AddStepMenu
                allowed={allowed}
                onAdd={(kind) => onInsert(data.source, data.branch, kind)}
            >
                <button
                    type="button"
                    className={cn(
                        'nopan pointer-events-auto flex h-9 cursor-pointer items-center gap-1.5 rounded-lg border border-dashed border-foreground/25 bg-background px-3 text-sm font-medium outline-none hover:border-foreground/50 hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring/50',
                        data.first
                            ? 'border-solid border-primary bg-primary text-primary-foreground hover:bg-primary/90'
                            : 'text-muted-foreground hover:text-foreground',
                    )}
                >
                    <Plus className="size-4" />
                    {data.first ? t('Add the first step') : t('Add a step')}
                </button>
            </AddStepMenu>
        </div>
    );
}

/** The line between two steps, with its branch and a "+" to insert. */
function FlowEdge({
    id,
    source,
    sourceX,
    sourceY,
    targetX,
    targetY,
    data,
}: EdgeProps<FlowEdgeType>) {
    const { t } = useTranslation();
    const { allowed, onInsert } = useCanvas();
    const [path] = getSmoothStepPath({
        sourceX,
        sourceY,
        targetX,
        targetY,
        sourcePosition: Position.Bottom,
        targetPosition: Position.Top,
        borderRadius: 12,
        centerY: sourceY + 32,
    });
    const branch = data?.branch ?? null;

    return (
        <>
            <BaseEdge
                id={id}
                path={path}
                style={{
                    stroke: 'color-mix(in oklab, var(--foreground) 28%, transparent)',
                    strokeWidth: 1.5,
                }}
            />
            <EdgeLabelRenderer>
                <div
                    className="nopan pointer-events-auto absolute flex items-center gap-1"
                    style={{
                        transform: `translate(-50%, -50%) translate(${targetX}px, ${targetY - 30}px)`,
                    }}
                >
                    {branch && (
                        <span
                            className={cn(
                                'rounded-md border bg-background px-2 py-0.5 text-xs font-medium',
                                branch === 'false' && 'text-muted-foreground',
                            )}
                        >
                            {branch === 'true' ? t('Yes') : t('No')}
                        </span>
                    )}
                    {data?.insertable && (
                        <AddStepMenu
                            allowed={allowed}
                            onAdd={(kind) => onInsert(source, branch, kind)}
                        >
                            <button
                                type="button"
                                aria-label={t('Insert a step here')}
                                className="relative flex size-6 cursor-pointer items-center justify-center rounded-full border bg-background text-muted-foreground outline-none after:absolute after:-inset-2 hover:border-foreground/40 hover:text-foreground focus-visible:ring-3 focus-visible:ring-ring/50"
                            >
                                <Plus className="size-3.5" />
                            </button>
                        </AddStepMenu>
                    )}
                </div>
            </EdgeLabelRenderer>
        </>
    );
}

const nodeTypes = { step: StepNode, end: EndNode };
const edgeTypes = { flow: FlowEdge };

/**
 * The canvas (PRD 13.6): React Flow draws, pans and zooms; the layout is
 * computed, so a flow is always tidy and nothing has to be dragged.
 */
export function FlowCanvas({
    flow,
    ...actions
}: CanvasActions & { flow: WhatsAppFlow }) {
    const { t } = useTranslation();

    const { nodes, edges } = useMemo(() => {
        const layout = layoutFlow(flow);
        const endId = (source: string, branch: WhatsAppFlowBranch) =>
            `end-${source}-${branch ?? 'next'}`;

        const nodes: (StepNodeType | EndNodeType)[] = [
            // Reading order, so Tab goes down the flow.
            ...[...layout.nodes]
                .sort((a, b) => a.y - b.y || a.x - b.x)
                .map(({ node, x, y }): StepNodeType => ({
                    id: node.id,
                    type: 'step',
                    position: { x, y },
                    width: NODE_WIDTH,
                    height: NODE_HEIGHT,
                    data: { step: node },
                })),
            ...layout.ends.map(({ source, branch, x, y }): EndNodeType => ({
                id: endId(source, branch),
                type: 'end',
                position: { x, y },
                width: NODE_WIDTH,
                height: 36,
                data: { source, branch, first: flow.nodes.length === 1 },
            })),
        ];

        const edges: FlowEdgeType[] = [
            ...flow.edges.map((e): FlowEdgeType => ({
                id: e.id,
                type: 'flow',
                source: e.source,
                target: e.target,
                data: { branch: e.sourceHandle ?? null, insertable: true },
            })),
            ...layout.ends.map(({ source, branch }): FlowEdgeType => ({
                id: `edge-${endId(source, branch)}`,
                type: 'flow',
                source,
                target: endId(source, branch),
                data: { branch, insertable: false },
            })),
        ];

        return { nodes, edges };
    }, [flow]);

    return (
        <CanvasContext.Provider
            value={{ ...actions, allowed: stepKinds(flow) }}
        >
            <ReactFlow
                // Left alone, the canvas follows the computer's theme, not the app's.
                className="[color-scheme:inherit]! [--xy-background-color:transparent]"
                nodes={nodes}
                edges={edges}
                nodeTypes={nodeTypes}
                edgeTypes={edgeTypes}
                nodesDraggable={false}
                nodesConnectable={false}
                nodesFocusable={false}
                edgesFocusable={false}
                elementsSelectable={false}
                deleteKeyCode={null}
                panOnScroll
                minZoom={0.3}
                maxZoom={1.25}
                fitView
                fitViewOptions={{ maxZoom: 1, padding: 0.15 }}
                aria-label={t('Automation flow')}
            >
                <Background
                    gap={20}
                    size={1.5}
                    color="color-mix(in oklab, var(--foreground) 14%, transparent)"
                />
                <Controls
                    showInteractive={false}
                    className="overflow-hidden rounded-lg border bg-background shadow-sm [&_button]:flex [&_button]:size-8 [&_button]:cursor-pointer [&_button]:items-center [&_button]:justify-center [&_button:hover]:bg-accent [&_svg]:size-3 [&_svg]:fill-current"
                />
            </ReactFlow>
        </CanvasContext.Provider>
    );
}
