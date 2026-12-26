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
    draft: 'border-transparent bg-muted text-muted-foreground',
    pending: 'border-transparent bg-[#EFA22C]/12 text-[#A87110]',
    approved:
        'border-transparent bg-emerald-500/12 text-emerald-700 dark:text-emerald-400',
    rejected: 'border-transparent bg-destructive/10 text-destructive',
    paused: 'border-transparent bg-[#EFA22C]/12 text-[#A87110]',
    disabled: 'border-transparent bg-destructive/10 text-destructive',
};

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
                'font-semibold',
                templateStatusColors[status],
                className,
            )}
        >
            {t(templateStatusLabels[status])}
        </Badge>
    );
}
