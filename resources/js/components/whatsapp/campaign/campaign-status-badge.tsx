import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { WhatsAppCampaignStatus } from '@/types';

const statuses: Record<
    WhatsAppCampaignStatus,
    { label: string; tone: string }
> = {
    draft: {
        label: 'Draft',
        tone: 'border-transparent bg-muted text-muted-foreground',
    },
    scheduled: {
        label: 'Scheduled',
        tone: 'border-transparent bg-info/10 text-info',
    },
    sending: {
        label: 'Sending',
        tone: 'border-transparent bg-primary/10 text-primary',
    },
    paused: {
        label: 'Paused',
        tone: 'border-transparent bg-[#EFA22C]/12 text-[#A87110] dark:text-[#EFA22C]',
    },
    done: {
        label: 'Finished',
        tone: 'border-transparent bg-emerald-500/12 text-emerald-700 dark:text-emerald-400',
    },
    cancelled: {
        label: 'Cancelled',
        tone: 'border-transparent bg-muted text-muted-foreground',
    },
};

export function CampaignStatusBadge({
    status,
}: {
    status: WhatsAppCampaignStatus;
}) {
    const { t } = useTranslation();

    return (
        <Badge
            variant="outline"
            className={cn('font-semibold', statuses[status].tone)}
        >
            {t(statuses[status].label)}
        </Badge>
    );
}
