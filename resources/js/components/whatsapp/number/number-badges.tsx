import { Star } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';

/** Whether the number can send right now. */
export function NumberStatusBadge({ status }: { status: string }) {
    const { t } = useTranslation();
    const active = status === 'active';

    return (
        <Badge
            variant="outline"
            className={cn(
                'gap-1.5 border-transparent font-semibold',
                active
                    ? 'bg-success/12 text-success-text'
                    : 'bg-destructive/10 text-destructive-text',
            )}
        >
            <span aria-hidden className="size-1.5 rounded-full bg-current" />
            {active
                ? t('Connected')
                : status === 'token_invalid'
                  ? t('Token expired')
                  : t('Disconnected')}
        </Badge>
    );
}

export function DefaultBadge() {
    const { t } = useTranslation();

    return (
        <Badge className="gap-1 bg-primary/10 font-semibold text-primary dark:text-foreground">
            <Star className="size-3" />
            {t('Default')}
        </Badge>
    );
}
