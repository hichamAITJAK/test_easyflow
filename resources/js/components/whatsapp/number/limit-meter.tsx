import { Progress } from '@/components/ui/progress';
import { cn } from '@/lib/utils';
import { NEAR_LIMIT } from '@/lib/whatsapp-number';

/** How much of Meta's daily limit is used. */
export function LimitMeter({
    used,
    limit,
    label,
    className,
}: {
    used: number;
    limit: number;
    label: string;
    className?: string;
}) {
    const ratio = Math.min(1, used / limit);

    return (
        <Progress
            value={ratio * 100}
            aria-label={label}
            className={cn(
                'h-1.5',
                ratio >= 0.95
                    ? '*:data-[slot=progress-indicator]:bg-destructive'
                    : ratio >= NEAR_LIMIT
                      ? '*:data-[slot=progress-indicator]:bg-warning'
                      : '*:data-[slot=progress-indicator]:bg-success',
                className,
            )}
        />
    );
}
