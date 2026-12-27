import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { WhatsAppTemplateStatus } from '@/types';

export const templateStatusLabels: Record<WhatsAppTemplateStatus, string> = {
    draft: 'Draft',
    pending: 'In review',
    approved: 'Approved',
    rejected: 'Rejected',
    paused: 'Paused',
    disabled: 'Disabled',
};

const templateStatusColors: Record<WhatsAppTemplateStatus, string> = {
    draft: 'bg-muted text-muted-foreground',
    pending: 'bg-warning/20 text-warning-text',
    approved: 'bg-success/12 text-success-text',
    rejected: 'bg-destructive/10 text-destructive',
    paused: 'bg-info/10 text-info-text',
    disabled: 'bg-destructive/10 text-destructive',
};

const templateStatusDots: Record<WhatsAppTemplateStatus, string> = {
    draft: 'bg-muted-foreground/60',
    pending: 'bg-warning',
    approved: 'bg-success',
    rejected: 'bg-destructive',
    paused: 'bg-info',
    disabled: 'bg-destructive',
};

export function TemplateStatusDot({
    status,
}: {
    status: WhatsAppTemplateStatus;
}) {
    return (
        <span
            aria-hidden
            className={cn(
                'size-1.5 shrink-0 rounded-full',
                templateStatusDots[status],
            )}
        />
    );
}

export function TemplateStatusBadge({
    status,
    className,
}: {
    status: WhatsAppTemplateStatus;
    className?: string;
}) {
    const { t } = useTranslation();

    return (
        <Badge
            variant="outline"
            className={cn(
                'gap-1.5 border-transparent font-semibold',
                templateStatusColors[status],
                className,
            )}
        >
            <TemplateStatusDot status={status} />
            {t(templateStatusLabels[status])}
        </Badge>
    );
}
