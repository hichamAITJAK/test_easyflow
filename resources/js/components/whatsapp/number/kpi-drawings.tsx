import {
    Check,
    Coins,
    Megaphone,
    MessageCircleReply,
    ShoppingBag,
    Truck,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { WhatsAppIcon } from '@/components/icons/whatsapp-icon';
import { cn } from '@/lib/utils';

/**
 * The drawings beside the four figures of a number. Decoration only: the
 * figures say everything.
 */
const dash =
    'fill-none stroke-primary/35 [stroke-dasharray:3_4] motion-safe:animate-[dash-flow_1.6s_linear_infinite]';

/** One flow, from its start to its two ends. */
export function FlowDrawing() {
    return (
        <svg aria-hidden viewBox="0 0 84 132" className="h-28 stroke-[2]">
            <path
                className={dash}
                d="M42 12V40M42 54V74M42 92v12H18v12M42 104h24v12"
            />
            <circle cx={42} cy={8} r={6} className="fill-primary" />
            <g className="fill-card stroke-primary">
                <circle cx={42} cy={47} r={6.5} />
                <rect
                    x={35}
                    y={76}
                    width={14}
                    height={14}
                    rx={2}
                    transform="rotate(45 42 83)"
                />
                <circle cx={18} cy={122} r={6.5} />
                <circle cx={66} cy={122} r={6.5} />
            </g>
        </svg>
    );
}

function Chip({
    x,
    y,
    icon: Icon,
    className,
}: {
    x: number;
    y: number;
    icon: LucideIcon;
    className: string;
}) {
    return (
        <g transform={`translate(${x - 17} ${y - 17})`}>
            <rect
                width={34}
                height={34}
                rx={11}
                className="fill-card stroke-border"
            />
            <Icon x={8} y={8} width={18} height={18} className={className} />
        </g>
    );
}

/** Orders, parcels and campaigns, all going out from one number. */
export function SourcesDrawing() {
    return (
        <svg aria-hidden viewBox="0 0 190 140" className="h-26 stroke-[1.6]">
            <path
                className={dash}
                d="M42 22C90 22 92 64 128 68M42 70H128M42 118C90 118 92 76 128 72"
            />
            <Chip x={22} y={22} icon={ShoppingBag} className="text-primary" />
            <Chip x={22} y={70} icon={Truck} className="text-warning-text" />
            <Chip x={22} y={118} icon={Megaphone} className="text-chart-2" />
            <circle cx={156} cy={70} r={32} className="fill-muted" />
            <circle cx={156} cy={70} r={25} className="fill-primary" />
            <foreignObject x={144} y={58} width={24} height={24}>
                <WhatsAppIcon className="size-6 text-primary-foreground" />
            </foreignObject>
        </svg>
    );
}

const TICKS = 44;

/** Delivered out of sent, as a ring of ticks. */
export function GaugeDrawing({
    rate,
    value,
    label,
}: {
    rate: number;
    value: string;
    label: string;
}) {
    return (
        <svg aria-hidden viewBox="0 0 140 140" className="h-28">
            {Array.from({ length: TICKS }, (_, i) => (
                <line
                    key={i}
                    x1={114}
                    y1={70}
                    x2={128}
                    y2={70}
                    strokeWidth={4.2}
                    strokeLinecap="round"
                    transform={`rotate(${135 + (270 * i) / (TICKS - 1)} 70 70)`}
                    className={cn(
                        i < Math.round(TICKS * rate)
                            ? 'stroke-chart-1'
                            : 'stroke-border',
                    )}
                />
            ))}
            <text
                x={70}
                y={74}
                textAnchor="middle"
                className="fill-foreground text-xl font-semibold tabular-nums"
            >
                {value}
            </text>
            <text
                x={70}
                y={92}
                textAnchor="middle"
                className="fill-muted-foreground text-[11px]"
            >
                {label}
            </text>
        </svg>
    );
}

/** The bill, with what makes it. */
export function CostDrawing() {
    return (
        <svg aria-hidden viewBox="0 0 190 140" className="h-26 stroke-[1.6]">
            <ellipse className={dash} cx={98} cy={70} rx={76} ry={46} />
            <rect
                x={72}
                y={44}
                width={52}
                height={52}
                rx={15}
                className="fill-primary"
            />
            <Coins
                x={85}
                y={57}
                width={26}
                height={26}
                className="text-primary-foreground"
            />
            <Chip x={30} y={50} icon={Check} className="text-success-text" />
            <Chip x={160} y={34} icon={Megaphone} className="text-chart-2" />
            <Chip
                x={160}
                y={106}
                icon={MessageCircleReply}
                className="text-primary"
            />
        </svg>
    );
}
